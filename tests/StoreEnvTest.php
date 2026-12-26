<?php

use LaraKube\AppSchema\Env\EnvSecrets;
use LaraKube\AppSchema\Env\StoreEnv;

function storeEnvRows(array $blueprint, array $example): array
{
    return collect(StoreEnv::plan($blueprint, $example))->keyBy('key')->all();
}

it('names secrets by their name or their value', function (string $key, string $value, bool $secret) {
    expect(EnvSecrets::nameMatch($key) !== null || EnvSecrets::valueReason($value) !== null)->toBe($secret);
})->with([
    'a password' => ['SMTP_PASS', 'x', true],
    'an api token' => ['GITHUB_TOKEN', 'x', true],
    'a title' => ['SITE_TITLE', 'Hello', false],
    'credentials in a url' => ['UPSTREAM', 'https://user:pw@example.com', true],
    'a pem block' => ['CERT', '-----BEGIN CERTIFICATE-----', true],
    'a plain url' => ['UPSTREAM', 'https://example.com', false],
]);

it('leaves out the keys the package sets for what the app uses', function () {
    $blueprint = ['framework' => 'laravel-rust', 'database' => 'postgres', 'queueDriver' => 'redis', 'objectStorage' => 'seaweedfs'];
    $rows = storeEnvRows($blueprint, ['APP_KEY' => '', 'APP_DEBUG' => 'true', 'DATABASE_URL' => '', 'DB_PASSWORD' => '', 'REDIS_URL' => '', 'QUEUE_CONNECTION' => 'sync', 'AWS_BUCKET' => '', 'MAIL_HOST' => 'mailpit', 'SITE_TITLE' => 'Hi']);

    foreach (['APP_KEY', 'APP_DEBUG', 'DATABASE_URL', 'DB_PASSWORD', 'REDIS_URL', 'QUEUE_CONNECTION', 'AWS_BUCKET', 'MAIL_HOST'] as $key) {
        expect($rows[$key]['set_by_larakube'])->toBeTrue($key);
    }
    expect($rows['SITE_TITLE'])->toBe(['key' => 'SITE_TITLE', 'set_by_larakube' => false, 'by_default' => 'fixed', 'secret' => false, 'suggested' => null]);
});

it('leaves the parts an app doesn\'t use to the publisher', function () {
    $rows = storeEnvRows(['framework' => 'laravel-go'], ['DATABASE_URL' => 'postgres://x:y@db/app', 'REDIS_URL' => 'redis://cache', 'AWS_BUCKET' => 'files']);

    expect($rows['DATABASE_URL'])->toMatchArray(['set_by_larakube' => false, 'by_default' => 'skip', 'secret' => true])
        ->and($rows['REDIS_URL'])->toMatchArray(['set_by_larakube' => false, 'by_default' => 'fixed', 'secret' => false])
        ->and($rows['AWS_BUCKET'])->toMatchArray(['set_by_larakube' => false, 'by_default' => 'fixed']);
});

it('gives log keys the framework\'s suggestion, and keeps them the publisher\'s', function () {
    $rows = storeEnvRows(['framework' => 'laravel-rust'], ['LOG_CHANNEL' => 'stack', 'LOG_LEVEL' => '']);

    expect($rows['LOG_CHANNEL'])->toBe(['key' => 'LOG_CHANNEL', 'set_by_larakube' => false, 'by_default' => 'fixed', 'secret' => false, 'suggested' => 'stderr'])
        ->and($rows['LOG_LEVEL']['suggested'])->toBe('info');
});

it('leaves secrets and empty keys out by default, and follows the app\'s own overrides', function () {
    $rows = storeEnvRows(['framework' => 'laravel-rust', 'envKeys' => ['PUBLIC_KEY_ID' => ['secret' => false], 'BRAND' => ['secret' => true]]], [
        'STRIPE_SECRET' => 'sk_test', 'FOOTER' => '', 'VITE_PUSHER_KEY' => 'abc', 'PUBLIC_KEY_ID' => 'k1', 'BRAND' => 'Acme',
    ]);

    expect($rows['STRIPE_SECRET'])->toMatchArray(['by_default' => 'skip', 'secret' => true])
        ->and($rows['FOOTER'])->toMatchArray(['by_default' => 'skip', 'secret' => false])
        ->and($rows['VITE_PUSHER_KEY'])->toMatchArray(['by_default' => 'fixed', 'secret' => false])
        ->and($rows['PUBLIC_KEY_ID'])->toMatchArray(['by_default' => 'fixed', 'secret' => false])
        ->and($rows['BRAND'])->toMatchArray(['by_default' => 'skip', 'secret' => true]);
});

it('sets Laravel PHP\'s own database and Redis keys', function (): void {
    $keys = StoreEnv::setByPackage(['framework' => 'laravel', 'database' => 'postgres', 'cacheDriver' => 'redis']);

    expect($keys)->toContain('DB_URL', 'DB_HOST', 'DATABASE_URL', 'REDIS_HOST', 'REDIS_URL')
        ->and(StoreEnv::setByPackage(['framework' => 'laravel-go', 'database' => 'postgres']))->not->toContain('DB_HOST');
});

it('gives a Node server its own keys, and a site of plain files none', function (): void {
    $node = StoreEnv::setByPackage(['framework' => 'nestjs', 'database' => 'postgres', 'cacheDriver' => 'redis']);
    $site = StoreEnv::setByPackage(['framework' => 'docusaurus', 'database' => 'postgres', 'cacheDriver' => 'redis', 'objectStorage' => 'garage']);

    expect($node)->toContain('PORT', 'HOST', 'NODE_ENV', 'APP_URL', 'DATABASE_URL', 'REDIS_URL')
        ->and($node)->not->toContain('APP_KEY', 'SERVER_PORT', 'DB_CONNECTION', 'CACHE_STORE')
        ->and($site)->toBe([]);
});

it('treats an Astro or Vite site as plain files whose public values belong to the build', function (string $framework, string $prefix): void {
    expect(StoreEnv::setByPackage(['framework' => $framework, 'database' => 'postgres']))->toBe([])
        ->and(StoreEnv::framework($framework)['build_prefixes'])->toBe([$prefix])
        ->and(StoreEnv::framework($framework)['services'])->toBeFalse();
})->with([['astro', 'PUBLIC_'], ['vite', 'VITE_']]);
