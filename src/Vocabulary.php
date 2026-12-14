<?php

namespace LaraKube\AppSchema;

/**
 * The fixed words an app package may use. The LaraKube CLI's generators and
 * allocators read these same lists, so what the schema accepts and what the
 * CLI can actually do never drift apart.
 */
final class Vocabulary
{
    /** Secret kinds whose value is made from other secrets. */
    public const array DERIVED_SECRET_KINDS = ['argon2id', 'jwks', 'jwt'];

    public const array SECRET_KINDS = ['password', 'random_string', 'hex', 'base64', 'uuid', 'rsa', 'pkcs12', 'ec_keypair', 'prefixed_token', 'argon2id', 'jwks', 'jwt'];

    /** Folder names in a `files:` block. */
    public const string FILE_SET_FOLDER_PATTERN = '/^[A-Za-z0-9_-]+$/';

    public const array DATABASE_ENGINES = ['postgres', 'mysql', 'mariadb', 'sqlite'];

    /** Cluster deployment models supported by the package port engine. */
    public const array CLUSTER_TYPES = ['vps', 'managed'];

    /** Transport protocols accepted under top-level `ports:`. */
    public const array PORT_PROTOCOLS = ['tcp', 'udp'];

    /** Maximum ports a single `ports[].range` may open, keeping hostPort / UFW expansions bounded. */
    public const int MAX_PORT_RANGE_SPAN = 200;

    /** HTTP methods allowed in post-install `setup:` steps. */
    public const array SETUP_HTTP_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** Auth schemes supported for `setup:` steps against `${credentials_secret}`. */
    public const array SETUP_AUTH_SCHEMES = ['basic', 'bearer', 'header'];

    /** Capabilities an app may declare under `provides:` or require under `requires.app:`. */
    public const array PROVIDED_CAPABILITIES = [
        'container_registry',
        'git_forge',
        'kubernetes_login',
        'oidc_provider',
        'secrets_backend',
        'dns',
        'mail',
        'jmap',
        'sfu',
        'vpn',
        'monitoring',
        'chat',
        'database',
        'redis',
        's3',
    ];

    /** Platform capabilities eligible for `exceptions:` (ADR 0048 / ADR 0054). */
    public const array PLATFORM_CAPABILITIES = [
        'kubernetes_login',
        'oidc_provider',
        'secrets_backend',
        'dns',
        'monitoring',
        'vpn',
        'database',
        'redis',
        's3',
    ];

    /**
     * Traefik Middleware types an app may ship. Each one only changes the app's own requests and
     * responses. Left out on purpose: forwardAuth (calls another service), chain and errors (point
     * at other middlewares or services, possibly in other namespaces), plugin (runs code), and
     * basicAuth/digestAuth (read a Secret).
     */
    public const array ALLOWED_MIDDLEWARE_TYPES = [
        'headers',
        'stripPrefix',
        'stripPrefixRegex',
        'addPrefix',
        'replacePath',
        'replacePathRegex',
        'redirectScheme',
        'redirectRegex',
        'compress',
        'buffering',
        'rateLimit',
        'inFlightReq',
        'retry',
        'ipAllowList',
        'contentType',
    ];

    /**
     * Middleware names LaraKube itself puts in an app's namespace: the SSO ForwardAuth middleware.
     * Any name containing `vpn-only` is reserved too, for the VPN-only middleware.
     */
    public const array RESERVED_MIDDLEWARE_NAMES = ['sso-forwardauth'];

    /** Sandbox exceptions permitted only on platform packages with staff approval. */
    public const array ALLOWED_EXCEPTION_KINDS = [
        'ClusterRole',
        'ClusterRoleBinding',
        'DaemonSet',
        'hostPath',
    ];

    /** Built-in CLI tools that satisfy capabilities until they become packages. */
    public const array BUILTIN_CAPABILITY_PROVIDERS = [
        'zitadel' => ['oidc_provider'],
        'openbao' => ['secrets_backend'],
        'external-dns' => ['dns'],
        'stalwart' => ['mail', 'jmap'],
        'livekit' => ['sfu'],
        'netbird' => ['vpn'],
        'grafana' => ['monitoring'],
        'matrix' => ['chat'],
    ];

    /** @return list<string> */
    public static function builtinProvidersFor(string $capability): array
    {
        $slugs = [];
        foreach (self::BUILTIN_CAPABILITY_PROVIDERS as $slug => $capabilities) {
            if (in_array($capability, $capabilities, true)) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    public static function capabilityLabel(string $capability): string
    {
        return match ($capability) {
            'oidc_provider' => 'single sign-on (OIDC)',
            'secrets_backend' => 'secrets storage (OpenBao)',
            'dns' => 'managed DNS',
            'mail' => 'mail server',
            'jmap' => 'mail (JMAP)',
            'sfu' => 'video calls (SFU)',
            'vpn' => 'mesh VPN',
            'monitoring' => 'monitoring',
            'chat' => 'team chat',
            'container_registry' => 'container registry',
            'git_forge' => 'Git forge',
            'kubernetes_login' => 'Kubernetes login',
            default => str_replace('_', ' ', $capability),
        };
    }

    /**
     * The secrets a derived secret is made from.
     *
     * @param  array<string, mixed>  $def
     * @return list<string>
     */
    public static function secretSources(array $def): array
    {
        $names = match ((string) ($def['kind'] ?? '')) {
            'argon2id' => [$def['hash_of'] ?? ''],
            'jwt' => [$def['signed_with'] ?? ''],
            'jwks' => [...(array) ($def['keys'] ?? []), ...(array) ($def['symmetric'] ?? [])],
            default => [],
        };

        return array_values(array_filter(array_map('strval', $names), static fn (string $n): bool => $n !== ''));
    }

    /** A bare, lower-case host name: no scheme, port, path or trailing dot. */
    public static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = (string) preg_replace('#^[a-z]+://#', '', $host);
        $host = (string) preg_replace('#[/:].*$#', '', $host);

        return trim($host, ". \t");
    }
}
