<?php

namespace LaraKube\AppSchema\Env;

/**
 * The env keys of a store app: which ones its package sets itself, and what the publisher's other
 * `.env.example` keys get when left alone. LaraKube Cloud asks this while drawing the store form.
 *
 * The table describes what the LaraKube CLI's packaging does; it doesn't decide it. A conformance test in
 * the CLI runs every combination the store accepts through both and fails on any difference (CLI ADR
 * 0042, amendment "Shared store rules").
 */
final class StoreEnv
{
    /**
     * Per store framework:
     * - `forced`: what every install gets, whatever the publisher picks;
     * - `suggested`: what a key gets when the publisher leaves it alone, though it stays theirs to choose;
     * - `secret`: keys the framework treats as secret whatever their name;
     * - `build_prefixes`: keys baked into the image build, which are never secret by name;
     * - `database` and `redis`, when the framework has names of its own for them: the extra keys the
     *   package sets for an engine, and for Redis;
     * - `always`, when the framework isn't a Laravel one: the keys its package sets in place of ALWAYS;
     * - `services`, false for a site of plain files: it has no database, Redis or storage to set keys for.
     *
     * @var array<string, array{forced: array<string, string>, suggested: array<string, string>, secret: list<string>, build_prefixes: list<string>, database?: array<string, list<string>>, redis?: list<string>, always?: list<string>, services?: bool}>
     */
    public const array FRAMEWORKS = [
        'laravel' => self::LARAVEL_PHP,
        'laravel-go' => self::LARAVEL_FAMILY,
        'laravel-rust' => self::LARAVEL_FAMILY,
        'nestjs' => self::NODE_SERVER,
        'docusaurus' => self::STATIC_SITE,
        // Their public values are built into the pages, so they are settings of the build and never secret.
        'astro' => ['build_prefixes' => ['PUBLIC_']] + self::STATIC_SITE,
        'vite' => ['build_prefixes' => ['VITE_']] + self::STATIC_SITE,
    ];

    /** Keys every store package sets: the address, the app key, mail, and the cache and session stores. */
    public const array ALWAYS = [
        'APP_KEY', 'APP_NAME', 'APP_URL', 'ASSET_URL', 'CACHE_STORE', 'DB_CONNECTION', 'SESSION_DRIVER', 'SERVER_HOST', 'SERVER_PORT',
        'MAIL_MAILER', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_FROM_ADDRESS',
    ];

    /** @var array<string, list<string>> keys set for the app's database, by engine */
    public const array DATABASE = [
        'postgres' => ['DATABASE_URL', 'DB_PASSWORD'],
        'mysql' => ['DATABASE_URL', 'DB_PASSWORD'],
        'mariadb' => ['DATABASE_URL', 'DB_PASSWORD'],
        'sqlite' => ['DATABASE_URL', 'AUTORUN_LARAVEL_MIGRATION_SKIP_DB_CHECK'],
    ];

    /** Keys set when the app uses Redis, for its cache or its queue. */
    public const array REDIS = ['REDIS_URL', 'REDIS_DB', 'REDIS_CACHE_DB', 'QUEUE_CONNECTION'];

    /** Keys set when the app uses object storage. */
    public const array STORAGE = [
        'FILESYSTEM_DISK', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_DEFAULT_REGION', 'AWS_BUCKET',
        'AWS_ENDPOINT', 'AWS_URL', 'AWS_TEMPORARY_URL', 'AWS_USE_PATH_STYLE_ENDPOINT',
    ];

    private const array LARAVEL_FAMILY = [
        'forced' => ['APP_ENV' => 'production', 'APP_DEBUG' => 'false'],
        // A container's logs reach the server only through stdout and stderr.
        'suggested' => ['LOG_CHANNEL' => 'stderr', 'LOG_LEVEL' => 'info'],
        'secret' => ['DATABASE_URL'],
        'build_prefixes' => ['VITE_'],
    ];

    /** A Node server listens where HOST and PORT say, and reads its database and Redis from one address each. */
    private const array NODE_SERVER = [
        'forced' => ['NODE_ENV' => 'production'],
        'suggested' => [],
        'secret' => [],
        'build_prefixes' => [],
        'always' => [
            'APP_NAME', 'APP_URL', 'ASSET_URL', 'APP_ENV', 'APP_DEBUG', 'HOST', 'PORT',
            'MAIL_MAILER', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_FROM_ADDRESS',
        ],
        'database' => [
            'postgres' => ['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME'],
            'mysql' => ['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME'],
            'mariadb' => ['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME'],
            'sqlite' => ['DB_CONNECTION', 'DB_DATABASE'],
        ],
        'redis' => ['REDIS_HOST', 'REDIS_PORT'],
    ];

    /** A site of plain files reads nothing when it runs: what it needs was built into its pages. */
    private const array STATIC_SITE = [
        'forced' => [],
        'suggested' => [],
        'secret' => [],
        'build_prefixes' => [],
        'always' => [],
        'services' => false,
    ];

    /** Laravel PHP reads its database from DB_URL and DB_*, and has its own Redis and maintenance keys. */
    private const array LARAVEL_PHP = [
        'forced' => ['APP_ENV' => 'production', 'APP_DEBUG' => 'false'],
        'suggested' => ['LOG_CHANNEL' => 'stderr', 'LOG_LEVEL' => 'info'],
        'secret' => [],
        'build_prefixes' => ['VITE_'],
        'database' => [
            'postgres' => ['DB_URL', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME'],
            'mysql' => ['DB_URL', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME'],
            'mariadb' => ['DB_URL', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME'],
            'sqlite' => ['DB_DATABASE'],
        ],
        'redis' => ['REDIS_HOST', 'REDIS_PORT', 'APP_MAINTENANCE_DRIVER', 'APP_MAINTENANCE_STORE'],
    ];

    /** @return array{forced: array<string, string>, suggested: array<string, string>, secret: list<string>, build_prefixes: list<string>, database?: array<string, list<string>>, redis?: list<string>, always?: list<string>, services?: bool} */
    public static function framework(?string $framework): array
    {
        return self::FRAMEWORKS[$framework ?? ''] ?? ['forced' => [], 'suggested' => [], 'secret' => [], 'build_prefixes' => []];
    }

    /**
     * Every key a store package of this app sets itself.
     *
     * @param  array<mixed>  $blueprint  the app's .larakube.json
     * @return list<string>
     */
    public static function setByPackage(array $blueprint): array
    {
        $framework = self::framework(self::text($blueprint['framework'] ?? null) ?? 'laravel-rust');
        $keys = [...($framework['always'] ?? self::ALWAYS), ...array_keys($framework['forced'])];
        if (($framework['services'] ?? true) === false) {
            return array_values(array_unique($keys));
        }
        foreach (self::list($blueprint, 'database', 'databases') as $engine) {
            $keys = [...$keys, ...(self::DATABASE[$engine] ?? []), ...($framework['database'][$engine] ?? [])];
        }
        if (in_array('redis', self::list($blueprint, 'cacheDriver', 'cacheDrivers'), true) || self::text($blueprint['queueDriver'] ?? null) === 'redis') {
            $keys = [...$keys, ...self::REDIS, ...($framework['redis'] ?? [])];
        }
        if (self::list($blueprint, 'objectStorage', 'objectStorages') !== []) {
            $keys = [...$keys, ...self::STORAGE];
        }

        return array_values(array_unique($keys));
    }

    /**
     * What each `.env.example` key gets before the publisher chooses anything.
     *
     * @param  array<mixed>  $blueprint  the app's .larakube.json
     * @param  array<string, string>  $example  the `.env.example` keys and values
     * @return list<array{key: string, set_by_larakube: bool, by_default: string|null, secret: bool, suggested: string|null}>
     */
    public static function plan(array $blueprint, array $example): array
    {
        $framework = self::framework(self::text($blueprint['framework'] ?? null) ?? 'laravel-rust');
        $managed = array_fill_keys(self::setByPackage($blueprint), true);
        $overrides = is_array($blueprint['envKeys'] ?? null) ? $blueprint['envKeys'] : [];

        $rows = [];
        foreach ($example as $key => $value) {
            $key = (string) $key;
            if (isset($managed[$key])) {
                $rows[] = ['key' => $key, 'set_by_larakube' => true, 'by_default' => null, 'secret' => false, 'suggested' => null];

                continue;
            }

            $suggested = $framework['suggested'][$key] ?? null;
            $secret = self::isSecret($key, (string) $value, $framework, is_array($overrides[$key] ?? null) ? $overrides[$key] : []);
            $rows[] = [
                'key' => $key,
                'set_by_larakube' => false,
                'by_default' => $suggested !== null || (! $secret && (string) $value !== '') ? 'fixed' : 'skip',
                'secret' => $suggested === null && $secret,
                'suggested' => $suggested,
            ];
        }

        return $rows;
    }

    /**
     * @param  array{secret: list<string>, build_prefixes: list<string>, services?: bool}  $framework
     * @param  array<mixed>  $override
     */
    private static function isSecret(string $key, string $value, array $framework, array $override): bool
    {
        if (array_key_exists('secret', $override)) {
            return (bool) $override['secret'];
        }
        // What a site of plain files reads was built into its pages, where nothing stays secret.
        if (($framework['services'] ?? true) === false) {
            return false;
        }
        if (in_array($key, $framework['secret'], true)) {
            return true;
        }
        $buildKey = array_filter($framework['build_prefixes'], fn (string $prefix): bool => str_starts_with($key, $prefix)) !== [];
        if (! $buildKey && EnvSecrets::nameMatch($key) !== null) {
            return true;
        }

        return EnvSecrets::valueReason($value) !== null;
    }

    /**
     * A blueprint setting that can be one value or a list of them.
     *
     * @param  array<mixed>  $blueprint
     * @return list<string>
     */
    private static function list(array $blueprint, string $one, string $many): array
    {
        $values = [$blueprint[$one] ?? null, ...(is_array($blueprint[$many] ?? null) ? $blueprint[$many] : [])];

        return array_values(array_unique(array_filter(array_map(self::text(...), $values))));
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
