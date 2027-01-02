<?php

namespace LaraKube\AppSchema;

use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

/**
 * Parsed immutable representation of an `app.yaml` release definition.
 */
final readonly class AppSpec
{
    /**
     * @param  array<string, array<string, mixed>>  $images
     * @param  list<array<string, mixed>>  $inputs
     * @param  list<array<string, mixed>>  $settings
     * @param  array<string, string>  $env
     * @param  list<array<string, mixed>>  $secrets
     * @param  array<string, array<string, mixed>>  $requires
     * @param  list<array<string, mixed>>  $components
     * @param  list<array<string, mixed>>  $hosts
     * @param  array<string, mixed>  $wiring
     * @param  array<string, mixed>  $whiteLabel
     * @param  array<string, mixed>  $admin
     * @param  array<string, mixed>  $health
     * @param  array<string, mixed>  $backup
     * @param  array<string, mixed>  $access
     * @param  list<array<string, mixed>>  $manifests
     * @param  list<array<string, mixed>>  $exceptions
     * @param  array<string, array<string, mixed>>  $files  Folder sets people may manage on a volume, by name.
     * @param  array<string, array<string, mixed>>  $provides  What the app offers other LaraKube CLI features, by capability.
     * @param  array<int|string, mixed>  $ports  Non-HTTP public ports declared for L4/firewall/LoadBalancer handling.
     * @param  array<int|string, mixed>  $setup  Post-install / post-update HTTP steps declared under `setup:`.
     */
    public function __construct(
        public int $schema,
        public string $name,
        public string $slug,
        public string $version,
        public string $category,
        public ?string $icon,
        public string $description,
        public ?string $multiInstanceGroup,
        public bool $breaking,
        public ?string $upgradeNotes,
        public ?string $namespaceOverride,
        public array $images,
        public array $inputs,
        public array $settings,
        public array $env,
        public array $secrets,
        public array $requires,
        public array $components,
        public array $hosts,
        public array $wiring,
        public array $whiteLabel,
        public array $admin,
        public array $health,
        public array $backup,
        public array $access,
        public array $manifests,
        public array $exceptions,
        public string $rawYaml,
        public ?string $directory = null,
        public array $files = [],
        public array $provides = [],
        public array $ports = [],
        public bool $vpsOnly = false,
        public bool $invalidVpsOnly = false,
        public array $setup = [],
        public ?string $appVersion = null,
        public ?string $credentialsToken = null,
    ) {}

    /**
     * The name of the Secret holding the app's generated credentials: `{component}-credentials-{instance}`,
     * or another token in its place when the package names one (`credentials_token`), so an install made
     * before the package keeps its Secret.
     */
    public function credentialsSecretName(string $instance): string
    {
        return $this->tokenName($this->credentialsToken ?? 'credentials', $instance);
    }

    /**
     * The version people see: the upstream app's (`app_version`), or the package's own when the
     * package doesn't say. `version` is the package's release number, bumped on every change.
     */
    public function displayVersion(): string
    {
        return $this->appVersion ?? $this->version;
    }

    public static function fromDirectory(string $directory): self
    {
        $trimmed = rtrim($directory, '/');
        $manifestPath = "{$trimmed}/app.yaml";

        if (! is_file($manifestPath)) {
            throw new InvalidArgumentException("Missing app.yaml in '{$trimmed}'.");
        }

        $yaml = file_get_contents($manifestPath);
        if ($yaml === false) {
            throw new InvalidArgumentException("Unable to read '{$manifestPath}'.");
        }

        return self::fromYaml($yaml, $trimmed);
    }

    public static function fromYaml(string $yaml, ?string $directory = null): self
    {
        $parsed = Yaml::parse($yaml);
        if (! is_array($parsed)) {
            throw new InvalidArgumentException('app.yaml must parse to a YAML mapping.');
        }

        $env = [];
        foreach ((array) ($parsed['env'] ?? []) as $key => $value) {
            $env[(string) $key] = is_bool($value)
                ? ($value ? 'true' : 'false')
                : (string) $value;
        }

        $images = [];
        foreach ((array) ($parsed['images'] ?? []) as $key => $config) {
            if (is_array($config)) {
                $images[(string) $key] = $config;
            }
        }

        $requires = [];
        foreach ((array) ($parsed['requires'] ?? []) as $service => $config) {
            if (is_array($config)) {
                $requires[(string) $service] = $config;
            } elseif ((string) $service === 'app') {
                $requires['app'] = [$config];
            }
        }

        $invalidVpsOnly = array_key_exists('vps_only', $parsed) && ! is_bool($parsed['vps_only']);
        $vpsOnly = ! $invalidVpsOnly && (bool) ($parsed['vps_only'] ?? false);

        $rawPorts = $parsed['ports'] ?? null;
        if ($rawPorts === null) {
            $ports = [];
        } elseif (is_array($rawPorts)) {
            $ports = $rawPorts;
        } else {
            $ports = ['__invalid__' => $rawPorts];
        }

        $rawSetup = $parsed['setup'] ?? null;
        if ($rawSetup === null) {
            $setup = [];
        } elseif (is_array($rawSetup)) {
            $setup = $rawSetup;
        } else {
            $setup = ['__invalid__' => $rawSetup];
        }

        return new self(
            schema: (int) ($parsed['schema'] ?? 0),
            name: (string) ($parsed['name'] ?? ''),
            slug: (string) ($parsed['slug'] ?? ''),
            version: (string) ($parsed['version'] ?? ''),
            category: (string) ($parsed['category'] ?? ''),
            icon: isset($parsed['icon']) ? (string) $parsed['icon'] : null,
            description: (string) ($parsed['description'] ?? ''),
            multiInstanceGroup: isset($parsed['multi_instance_group']) && $parsed['multi_instance_group'] !== ''
                ? (string) $parsed['multi_instance_group']
                : null,
            breaking: (bool) ($parsed['breaking'] ?? false),
            upgradeNotes: isset($parsed['upgrade_notes']) && $parsed['upgrade_notes'] !== ''
                ? (string) $parsed['upgrade_notes']
                : null,
            namespaceOverride: isset($parsed['namespace']) && $parsed['namespace'] !== ''
                ? (string) $parsed['namespace']
                : null,
            images: $images,
            inputs: self::listOfMaps($parsed['inputs'] ?? []),
            settings: self::listOfMaps($parsed['settings'] ?? []),
            env: $env,
            secrets: self::listOfMaps($parsed['secrets'] ?? []),
            requires: $requires,
            components: self::listOfMaps($parsed['components'] ?? []),
            hosts: self::listOfMaps($parsed['hosts'] ?? []),
            wiring: (array) ($parsed['wiring'] ?? []),
            whiteLabel: (array) ($parsed['white_label'] ?? []),
            admin: (array) ($parsed['admin'] ?? []),
            health: (array) ($parsed['health'] ?? []),
            backup: (array) ($parsed['backup'] ?? []),
            access: (array) ($parsed['access'] ?? []),
            manifests: self::listOfMaps($parsed['manifests'] ?? []),
            exceptions: self::listOfMaps($parsed['exceptions'] ?? []),
            rawYaml: $yaml,
            files: (array) ($parsed['files'] ?? []),
            provides: (array) ($parsed['provides'] ?? []),
            ports: $ports,
            vpsOnly: $vpsOnly,
            invalidVpsOnly: $invalidVpsOnly,
            setup: $setup,
            directory: $directory !== null ? rtrim($directory, '/') : null,
            appVersion: array_key_exists('app_version', $parsed) && $parsed['app_version'] !== null
                ? (is_scalar($parsed['app_version']) ? (string) $parsed['app_version'] : '')
                : null,
            credentialsToken: array_key_exists('credentials_token', $parsed) && $parsed['credentials_token'] !== null
                ? (is_scalar($parsed['credentials_token']) ? (string) $parsed['credentials_token'] : '')
                : null,
        );
    }

    /**
     * The app's declaration for a capability under `provides:` (container_registry, git_forge), or
     * null when it doesn't offer it.
     *
     * @return array<string, mixed>|null
     */
    public function provides(string $capability): ?array
    {
        $declaration = $this->provides[$capability] ?? null;

        return is_array($declaration) ? $declaration : null;
    }

    /**
     * The package as an install with these answers has it: components, backup volumes, `provides:`
     * and `wiring:` entries whose `when:` doesn't hold are left out. Names don't change, because the
     * first component can't have a condition.
     *
     * @param  array<string, mixed>  $inputs
     */
    public function forInputs(array $inputs): self
    {
        $evaluator = new ExpressionEvaluator;
        $holds = static function (mixed $part) use ($evaluator, $inputs): bool {
            $when = is_array($part) ? ($part['when'] ?? null) : null;

            return ! is_string($when) || $when === '' || $evaluator->evaluate($when, $inputs);
        };

        $backup = $this->backup;
        if (is_array($backup['volumes'] ?? null)) {
            $backup['volumes'] = array_values(array_filter($backup['volumes'], $holds));
        }

        return new self(...[
            ...get_object_vars($this),
            'components' => array_values(array_filter($this->components, $holds)),
            'backup' => $backup,
            'provides' => array_filter($this->provides, $holds),
            'wiring' => array_filter($this->wiring, $holds),
        ]);
    }

    /**
     * Whether an input is asked at all, given the other answers: one whose `when:` doesn't hold is
     * hidden, so it can't be missing.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $inputs
     */
    public static function inputApplies(array $input, array $inputs): bool
    {
        $when = $input['when'] ?? null;

        return ! is_string($when) || $when === '' || (new ExpressionEvaluator)->evaluate($when, $inputs);
    }

    public function defaultNamespace(): string
    {
        return $this->namespaceOverride ?: "larakube-{$this->slug}";
    }

    public function primaryComponentName(): string
    {
        $first = $this->components[0]['name'] ?? '';

        return is_string($first) && $first !== '' ? $first : $this->slug;
    }

    /**
     * Each host's name, keyed by its prefix. The first host is the one installed on; a later host
     * with `subdomain: true` is `<prefix>.<first host>`, and any other is the first host. Names the
     * caller gives (`$given`) win.
     *
     * @param  array<string, string>  $given
     * @return array<string, string>
     */
    public function hostNames(string $mainHost, array $given = []): array
    {
        $names = [];
        foreach ($this->hosts as $index => $host) {
            $prefix = (string) ($host['prefix'] ?? $this->slug);
            if ($prefix === '' || isset($names[$prefix])) {
                continue;
            }
            $names[$prefix] = $given[$prefix]
                ?? ($index > 0 && ($host['subdomain'] ?? false) === true ? "{$prefix}.{$mainHost}" : $mainHost);
        }

        return $names;
    }

    /**
     * Hosts besides the first that only this instance may serve: its subdomain hosts, whether or not
     * their `when:` holds today, so switching one on later can't collide.
     *
     * @param  array<string, string>  $given
     * @return list<string>
     */
    public function reservedExtraHosts(string $mainHost, array $given = []): array
    {
        return array_values(array_filter(
            $this->hostNames($mainHost, $given),
            static fn (string $name): bool => $name !== $mainHost,
        ));
    }

    /**
     * ADR 0021 deployment/service/resource stem (`{component}` or `{component}-{instance}`).
     */
    public function resourceStem(string $instance, ?string $component = null): string
    {
        $stem = $component !== null && $component !== '' ? $component : $this->primaryComponentName();

        return $instance === '' ? $stem : "{$stem}-{$instance}";
    }

    /**
     * The Middlewares the app ships that `hosts[i].middlewares` adds to that host's Ingress, by
     * name, unrendered (they may hold `${name}` and `${instance}`).
     *
     * @return list<string>
     */
    public function hostMiddlewares(int $index): array
    {
        $names = $this->hosts[$index]['middlewares'] ?? [];
        if (! is_array($names)) {
            return [];
        }

        return array_values(array_filter($names, static fn (mixed $name): bool => is_string($name) && $name !== ''));
    }

    /** The app's VPN-only Middleware: `wiring.vpn.middleware_name`, or `<slug>-vpn-only-<instance>`. */
    public function vpnMiddlewareName(string $instance): string
    {
        $configured = $this->wiring['vpn']['middleware_name'] ?? null;

        return is_string($configured) && $configured !== ''
            ? strtr($configured, ['${instance}' => $instance, '${name}' => $this->resourceStem($instance)])
            : $this->tokenName('vpn-only', $instance);
    }

    /**
     * The buckets `requires.s3.buckets` declares, by name, in order, each with whether anyone may
     * read its objects without a signature. An app that lists none gets one private bucket named
     * `storage`.
     *
     * @return array<string, array{public: bool}>
     */
    public function s3Buckets(): array
    {
        $declared = $this->requires['s3']['buckets'] ?? null;
        $buckets = [];

        foreach (is_array($declared) ? $declared : [] as $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? null) : $entry;
            if (is_string($name) && $name !== '') {
                $buckets[$name] = ['public' => is_array($entry) && ($entry['public'] ?? false) === true];
            }
        }

        return $buckets === [] ? ['storage' => ['public' => false]] : $buckets;
    }

    /**
     * Whether people's browsers load the app's files straight from the storage
     * (`requires.s3.public_url: required`), as with signed links. Such an app is broken on a
     * storage only its server can reach.
     */
    public function requiresPublicFileAddress(): bool
    {
        return ($this->requires['s3']['public_url'] ?? null) === 'required';
    }

    /**
     * One of the app's buckets on the Commons object storage: `<slug>-<bucket>-<instance>`,
     * lower-case and within S3's 63-character limit. Without a name, the first declared bucket
     * (`<slug>-storage-<instance>` for an app that declares none).
     */
    public function commonsBucket(string $instance, ?string $bucket = null): string
    {
        $bucket ??= (string) array_key_first($this->s3Buckets());
        $name = $instance === '' ? "{$this->slug}-{$bucket}" : "{$this->slug}-{$bucket}-{$instance}";
        $name = trim((string) preg_replace('/[^a-z0-9-]+/', '-', strtolower($name)), '-');

        return substr($name, 0, 63);
    }

    /**
     * The Commons database, login and Redis tenant this app's instance owns: `<slug>_<instance>`,
     * dashes as underscores (Postgres identifiers can't hold an unquoted dash). The same name the
     * built-in commands give a canonically named tool, so a data install adopts a live one.
     */
    public function commonsTenant(string $instance): string
    {
        $slug = str_replace('-', '_', $this->slug);

        return $instance === '' ? $slug : $slug.'_'.str_replace('-', '_', $instance);
    }

    /**
     * The databases `requires.database.extra` declares, by name: more databases of the app's own,
     * reached with the same login as its main one.
     *
     * @return list<string>
     */
    public function extraDatabases(): array
    {
        $extra = $this->requires['database']['extra'] ?? null;

        return is_array($extra) ? array_values(array_unique(array_filter($extra, fn (mixed $name): bool => is_string($name) && $name !== ''))) : [];
    }

    /** One of the app's extra databases on the Commons: `<slug>_<name>_<instance>`. */
    public function commonsExtraDatabase(string $instance, string $name): string
    {
        $stem = str_replace('-', '_', "{$this->slug}-{$name}");

        return $instance === '' ? $stem : $stem.'_'.str_replace('-', '_', $instance);
    }

    /**
     * ADR 0021 sub-resource name (`{component}-{token}-{instance}`).
     */
    public function tokenName(string $token, string $instance, ?string $component = null): string
    {
        $stem = $component !== null && $component !== '' ? $component : $this->primaryComponentName();

        return $instance === '' ? "{$stem}-{$token}" : "{$stem}-{$token}-{$instance}";
    }

    /**
     * Derive ADR 0012 instance slug from a domain hostname.
     */
    public static function instanceSlugFromHost(string $host): string
    {
        $normalized = Vocabulary::normalizeHost($host);
        $slug = strtolower(str_replace('.', '-', $normalized));
        $slug = trim((string) preg_replace('/[^a-z0-9-]/', '-', $slug), '-');

        return strlen($slug) > 40 ? substr($slug, 0, 32).'-'.substr(md5($slug), 0, 6) : $slug;
    }

    public function imageRef(string $key, bool $includeDigest = true): string
    {
        $image = $this->images[$key] ?? null;
        if ($image === null) {
            throw new InvalidArgumentException("Unknown image key '{$key}' in app '{$this->slug}'.");
        }

        $repository = (string) ($image['repository'] ?? '');
        $tag = (string) ($image['tag'] ?? '');
        $digest = (string) ($image['digest'] ?? '');

        $ref = $tag !== '' ? "{$repository}:{$tag}" : $repository;

        return $includeDigest && $digest !== '' ? "{$ref}@{$digest}" : $ref;
    }

    /**
     * Layer 1 env keys declared across `settings` and `env`.
     *
     * @return list<string>
     */
    public function declaredDefaultEnvKeys(): array
    {
        $keys = array_keys($this->env);
        foreach ($this->settings as $setting) {
            $key = (string) ($setting['key'] ?? '');
            if ($key !== '') {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Effective Layer 1 defaults key/value map merged from `settings` defaults and `env`.
     *
     * @return array<string, string>
     */
    public function defaultEnvMap(): array
    {
        $map = [];
        foreach ($this->settings as $setting) {
            $key = (string) ($setting['key'] ?? '');
            if ($key !== '' && array_key_exists('default', $setting)) {
                $val = $setting['default'];
                $map[$key] = is_bool($val) ? ($val ? 'true' : 'false') : (string) $val;
            }
        }

        foreach ($this->env as $key => $value) {
            $map[$key] = $value;
        }

        return $map;
    }

    public function hasOidc(): bool
    {
        return isset($this->wiring['oidc']) && is_array($this->wiring['oidc']);
    }

    /** Whether this package provides at least one platform capability (eligible for `exceptions:`). */
    public function isPlatformPackage(): bool
    {
        foreach (array_keys($this->provides) as $capability) {
            if (is_string($capability) && in_array($capability, Vocabulary::PLATFORM_CAPABILITIES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalized sandbox exceptions (`ClusterRole`, `ClusterRoleBinding`, `DaemonSet`, read-only `hostPath`).
     *
     * @return list<array{kind: string, reason: string, paths: list<string>, label: string}>
     */
    public function declaredExceptions(): array
    {
        $items = [];
        foreach ($this->exceptions as $exception) {
            $kind = is_string($exception['kind'] ?? null) ? trim($exception['kind']) : '';
            $reason = is_string($exception['reason'] ?? null) ? trim($exception['reason']) : '';
            if ($kind === '' || $reason === '') {
                continue;
            }

            $paths = [];
            if ($kind === 'hostPath' && is_array($exception['paths'] ?? null)) {
                $paths = array_values(array_unique(array_filter(
                    array_map(static fn (mixed $p): string => is_string($p) ? trim($p) : '', $exception['paths']),
                    static fn (string $p): bool => $p !== '',
                )));
                sort($paths);
            }

            $label = $kind === 'hostPath' && $paths !== []
                ? 'hostPath ('.implode(', ', $paths).')'
                : $kind;

            $items[] = [
                'kind' => $kind,
                'reason' => $reason,
                'paths' => $paths,
                'label' => $label,
            ];
        }

        return $items;
    }

    /**
     * Union of allowed read-only `hostPath` prefixes declared under `exceptions:`.
     *
     * @return list<string>
     */
    public function allowedHostPathPrefixes(): array
    {
        $prefixes = [];
        foreach ($this->declaredExceptions() as $exception) {
            if ($exception['kind'] === 'hostPath') {
                foreach ($exception['paths'] as $path) {
                    $prefixes[] = $path;
                }
            }
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * Whether a setup step sets something the app reads only when it starts, so its parts are
     * restarted once the steps have run.
     */
    public function restartsAfterSetup(): bool
    {
        foreach ($this->setup as $entry) {
            if (is_array($entry) && ($entry['restart'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalized post-install / post-update HTTP `setup:` steps.
     *
     * @return list<array{
     *   name: string,
     *   method: string,
     *   path: string,
     *   component: ?string,
     *   port: ?int,
     *   headers: array<string, string>,
     *   has_body: bool,
     *   body: mixed,
     *   auth: ?array{scheme: string, secret_key: string, username: ?string, header: ?string},
     *   skip_when: ?array{method: string, path: string, has_body: bool, body: mixed, status: ?int, json_path: ?string, has_equals: bool, equals: mixed, contains: ?string}
     * }>
     */
    public function setupSteps(): array
    {
        if ($this->setup === [] || ! array_is_list($this->setup)) {
            return [];
        }

        $steps = [];
        foreach ($this->setup as $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                continue;
            }
            $name = is_string($entry['name'] ?? null) ? trim($entry['name']) : '';
            $method = is_string($entry['method'] ?? null) ? strtoupper(trim($entry['method'])) : '';
            $path = is_string($entry['path'] ?? null) ? trim($entry['path']) : '';
            if ($name === '' || $method === '' || $path === '') {
                continue;
            }

            $headers = [];
            foreach ((array) ($entry['headers'] ?? []) as $hk => $hv) {
                if (is_string($hk) && $hk !== '' && is_scalar($hv)) {
                    $headers[$hk] = (string) $hv;
                }
            }

            $auth = null;
            if (is_array($entry['auth'] ?? null)) {
                $scheme = is_string($entry['auth']['scheme'] ?? null) ? strtolower(trim($entry['auth']['scheme'])) : '';
                $secretKey = is_string($entry['auth']['secret_key'] ?? null) ? trim($entry['auth']['secret_key']) : '';
                if ($scheme !== '' && $secretKey !== '') {
                    $auth = [
                        'scheme' => $scheme,
                        'secret_key' => $secretKey,
                        'username' => is_string($entry['auth']['username'] ?? null) && trim($entry['auth']['username']) !== ''
                            ? trim($entry['auth']['username'])
                            : null,
                        'header' => is_string($entry['auth']['header'] ?? null) && trim($entry['auth']['header']) !== ''
                            ? trim($entry['auth']['header'])
                            : null,
                    ];
                }
            }

            $skipWhen = null;
            if (is_array($entry['skip_when'] ?? null)) {
                $sw = $entry['skip_when'];
                $swMethod = is_string($sw['method'] ?? null) ? strtoupper(trim($sw['method'])) : '';
                $swPath = is_string($sw['path'] ?? null) ? trim($sw['path']) : '';
                if ($swMethod !== '' && $swPath !== '') {
                    $skipWhen = [
                        'method' => $swMethod,
                        'path' => $swPath,
                        'has_body' => array_key_exists('body', $sw) && $sw['body'] !== null,
                        'body' => $sw['body'] ?? null,
                        'status' => is_int($sw['status'] ?? null) ? $sw['status'] : null,
                        'json_path' => is_string($sw['json_path'] ?? null) && trim($sw['json_path']) !== ''
                            ? trim($sw['json_path'])
                            : null,
                        'has_equals' => array_key_exists('equals', $sw) && $sw['equals'] !== null,
                        'equals' => $sw['equals'] ?? null,
                        'contains' => is_string($sw['contains'] ?? null) && $sw['contains'] !== ''
                            ? $sw['contains']
                            : null,
                    ];
                }
            }

            $steps[] = [
                'name' => $name,
                'method' => $method,
                'path' => $path,
                'component' => is_string($entry['component'] ?? null) && trim($entry['component']) !== ''
                    ? trim($entry['component'])
                    : null,
                'port' => is_int($entry['port'] ?? null) ? $entry['port'] : null,
                'headers' => $headers,
                'has_body' => array_key_exists('body', $entry) && $entry['body'] !== null,
                'body' => $entry['body'] ?? null,
                'auth' => $auth,
                'skip_when' => $skipWhen,
            ];
        }

        return $steps;
    }

    /**
     * Public non-HTTP ports declared under `ports:`.
     *
     * @return list<array{name: string, protocol: string, port: ?int, target_port: ?int, range: ?string, component: string, preserve_client_ip: bool}>
     */
    public function declaredPorts(): array
    {
        if ($this->ports === [] || ! array_is_list($this->ports)) {
            return [];
        }

        $result = [];
        foreach ($this->ports as $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                continue;
            }
            $name = is_string($entry['name'] ?? null) ? trim($entry['name']) : '';
            $protocol = is_string($entry['protocol'] ?? null) ? strtolower(trim($entry['protocol'])) : '';
            $component = is_string($entry['component'] ?? null) ? trim($entry['component']) : '';
            $port = is_int($entry['port'] ?? null) ? $entry['port'] : null;
            $targetPort = is_int($entry['target_port'] ?? null) ? $entry['target_port'] : $port;
            $range = is_string($entry['range'] ?? null) ? trim($entry['range']) : null;
            if ($range === '') {
                $range = null;
            }

            if ($name === '' || $protocol === '' || $component === '' || ($port === null && $range === null)) {
                continue;
            }

            $result[] = [
                'name' => $name,
                'protocol' => $protocol,
                'port' => $port,
                'target_port' => $range !== null ? null : $targetPort,
                'range' => $range,
                'component' => $component,
                'preserve_client_ip' => ($entry['preserve_client_ip'] ?? false) === true,
            ];
        }

        return $result;
    }

    public function hasPortRanges(): bool
    {
        foreach ($this->declaredPorts() as $entry) {
            if ($entry['range'] !== null) {
                return true;
            }
        }

        return false;
    }

    /** Whether this package can only run on a single VPS (declared `vps_only: true` or uses port ranges). */
    public function requiresVps(): bool
    {
        return $this->vpsOnly || $this->hasPortRanges();
    }

    /**
     * Normalized L4 firewall port specifications (`ports` is a single port or `start-end` range).
     *
     * @return list<array{ports: string, protocol: string}>
     */
    public function firewallPortSpecs(): array
    {
        $specs = [];
        foreach ($this->declaredPorts() as $entry) {
            $ports = $entry['range'] ?? (string) $entry['port'];
            $specs[] = ['ports' => $ports, 'protocol' => $entry['protocol']];
        }

        return $specs;
    }

    /**
     * Capability dependencies declared under `requires.app:`.
     *
     * @return list<array{provides: string, hard: bool}>
     */
    public function appDependencies(): array
    {
        $entries = $this->requires['app'] ?? [];
        if (! is_array($entries)) {
            return [];
        }

        $deps = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $provides = is_string($entry['provides'] ?? null) ? trim($entry['provides']) : '';
            if ($provides === '') {
                continue;
            }
            $deps[] = [
                'provides' => $provides,
                'hard' => ($entry['hard'] ?? true) === true,
            ];
        }

        return $deps;
    }

    public function requiresPreBootOidc(): bool
    {
        if ((bool) ($this->wiring['oidc']['required'] ?? false)) {
            return true;
        }

        if (! $this->hasOidc()) {
            return false;
        }

        foreach ($this->appDependencies() as $dep) {
            if ($dep['provides'] === 'oidc_provider' && $dep['hard']) {
                return true;
            }
        }

        return false;
    }

    public function oidcRedirectPath(): ?string
    {
        $path = $this->wiring['oidc']['redirect_path'] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * The address the provider sends people back to: the app's first host, or the subdomain
     * `wiring.oidc.host` names when signing in happens on another of its hosts.
     */
    public function oidcHost(string $host): string
    {
        $prefix = $this->wiring['oidc']['host'] ?? null;
        $host = trim($host, '/');

        return is_string($prefix) && $prefix !== '' ? "{$prefix}.{$host}" : $host;
    }

    /**
     * Every redirect path the provider must accept: `redirect_path` first, then
     * `extra_redirect_paths` (e.g. a single-page app's silent token renewal page).
     *
     * @return list<string>
     */
    public function oidcRedirectPaths(): array
    {
        $main = $this->oidcRedirectPath();
        $extra = $this->wiring['oidc']['extra_redirect_paths'] ?? [];

        return array_values(array_unique(array_merge(
            $main === null ? [] : [$main],
            is_array($extra) ? array_values(array_filter($extra, is_string(...))) : [],
        )));
    }

    /**
     * `wiring.oidc.post_logout_redirect_paths`: where the provider may send people after signing
     * out. Apps that sign out through the provider need these, or it refuses the sign-out.
     *
     * @return list<string>
     */
    public function oidcPostLogoutPaths(): array
    {
        $paths = $this->wiring['oidc']['post_logout_redirect_paths'] ?? [];

        return is_array($paths) ? array_values(array_filter($paths, is_string(...))) : [];
    }

    /** A browser app that signs in without a client secret (PKCE), registered as a public client. */
    public function oidcPublicClient(): bool
    {
        return (bool) ($this->wiring['oidc']['public_client'] ?? false);
    }

    /**
     * `wiring.oidc.rbac_roles`: role key => label. When an app declares any, only people holding
     * one of them on the app's own Zitadel project can sign in.
     *
     * @return array<string, string>
     */
    public function oidcRbacRoles(): array
    {
        $roles = $this->wiring['oidc']['rbac_roles'] ?? [];
        if (! is_array($roles)) {
            return [];
        }

        $map = [];
        foreach ($roles as $key => $label) {
            if (is_string($key) && $key !== '') {
                $map[$key] = is_scalar($label) ? (string) $label : $key;
            }
        }

        return $map;
    }

    /** The Zitadel project that holds a role-gated app's roles: one per installed instance. */
    public function rbacProjectName(string $instance): string
    {
        return $this->resourceStem($instance);
    }

    /**
     * @return list<array{file: string, when: ?string, patch: bool}>
     */
    public function manifestFiles(): array
    {
        $files = [];
        foreach ($this->manifests as $entry) {
            $files[] = [
                'file' => (string) ($entry['file'] ?? ''),
                'when' => isset($entry['when']) && $entry['when'] !== '' ? (string) $entry['when'] : null,
                'patch' => (bool) ($entry['patch'] ?? false),
            ];
        }

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultInputs(): array
    {
        $defaults = [];
        foreach ($this->inputs as $input) {
            $key = (string) ($input['key'] ?? '');
            if ($key !== '' && array_key_exists('default', $input)) {
                $defaults[$key] = $input['default'];
            }
        }

        return $defaults;
    }

    /**
     * @return list<string>
     */
    public function secretInputKeys(): array
    {
        $keys = [];
        foreach ($this->inputs as $input) {
            if (($input['type'] ?? null) === 'secret' && isset($input['key'])) {
                $keys[] = (string) $input['key'];
            }
        }

        return $keys;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function listOfMaps(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
