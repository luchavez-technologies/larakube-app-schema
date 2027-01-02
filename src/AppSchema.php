<?php

namespace LaraKube\AppSchema;

use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Enforces `app.yaml` schema integrity, placeholder allow-lists, and
 * manifest safety refusals (ADR 0048).
 */
final class AppSchema
{
    /** Capabilities an app may declare under `provides:` or require under `requires.app:`. */
    public const array PROVIDED_CAPABILITIES = Vocabulary::PROVIDED_CAPABILITIES;

    /** API dialects a `git_forge` may speak. */
    public const array GIT_FORGE_APIS = ['forgejo'];

    /** @var list<string> */
    public const array ALLOWED_KINDS = [
        'Deployment',
        'StatefulSet',
        'Service',
        'Ingress',
        'ConfigMap',
        'Secret',
        'PersistentVolumeClaim',
        'Job',
        'CronJob',
        'ServiceAccount',
        'Role',
        'RoleBinding',
        'NetworkPolicy',
        'PodDisruptionBudget',
        'HorizontalPodAutoscaler',
        'Middleware',
    ];

    /** A Middleware's name: lowercase letters, digits and dashes, with `${name}` and `${instance}`. */
    private const string MIDDLEWARE_NAME_PATTERN = '/^(?:[a-z0-9-]|\$\{(?:name|instance)\})+$/';

    /** Tokens of the Secrets and ConfigMaps LaraKube makes for an app itself, which credentials_token may not take. */
    public const array RESERVED_SECRET_TOKENS = ['custom', 'defaults', 'app-spec', 'sso', 'oidc', 'meet', 'mail', 'smtp', 'database', 'redis', 'storage'];

    /** @var list<string> */
    private const array FIXED_PLACEHOLDERS = [
        'app.slug',
        'app.version',
        'namespace',
        'name',
        'instance',
        'host',
        'plex.namespace',
        'defaults_configmap',
        'custom_env_configmap',
        'custom_env_secret',
        'credentials_secret',
        'smtp_secret',
        'oidc_secret',
        'labels_yaml',
        'wiring.vpn.middleware',
        'wiring.forward_auth.middleware',
        'white_label.app_name',
        'white_label.logo_url',
        'ingress.annotations_yaml',
    ];

    public function __construct(
        private readonly ExpressionEvaluator $evaluator = new ExpressionEvaluator,
    ) {}

    public function validate(AppSpec $spec, bool $community = false, bool $requireDigests = true): ValidationResult
    {
        $errors = [];
        $warnings = [];

        $this->validateMetadata($spec, $community, $requireDigests, $errors);
        $this->validateOidcWiring($spec, $errors);
        $this->validateSecretDeclarations($spec, $errors);
        $this->validateFileSets($spec, $errors);
        $this->validateProvides($spec, $errors);
        $this->validateAppDependencies($spec, $errors);
        $this->validateExceptions($spec, $community, $errors);
        $this->validatePorts($spec, $errors);
        $this->validateSetup($spec, $errors);
        $this->validateHosts($spec, $errors);
        $this->validateConditionalParts($spec, $errors);
        foreach ($spec->requires as $key => $requirement) {
            if ((string) $key === 'app') {
                continue;
            }
            if (array_key_exists('roles', $requirement)) {
                $this->validateRoles($spec, (string) $key, $requirement, $errors);
            }
        }
        $this->validateManifests($spec, $community, $errors);

        return new ValidationResult($errors, $warnings);
    }

    /**
     * Inputs, components, backup volumes, `provides:` and `wiring:` entries may have a `when:` read
     * from the install's answers alone, since it is read again long after the install. The first
     * component names everything the app creates, so it can't be conditional.
     *
     * @param  list<string>  $errors
     */
    private function validateConditionalParts(AppSpec $spec, array &$errors): void
    {
        $parts = [];
        foreach ($spec->inputs as $index => $input) {
            $parts['inputs.'.(string) ($input['key'] ?? $index)] = $input;
        }
        foreach ($spec->components as $index => $component) {
            $label = 'components.'.(string) ($component['name'] ?? $index);
            if ($index === 0 && array_key_exists('when', $component)) {
                $errors[] = "{$label} names everything the app creates, so it can't have a when: condition.";

                continue;
            }
            $parts[$label] = $component;
        }
        foreach ((array) ($spec->backup['volumes'] ?? []) as $index => $volume) {
            $parts["backup.volumes[{$index}]"] = $volume;
        }
        foreach ($spec->provides as $capability => $def) {
            $parts["provides.{$capability}"] = $def;
        }
        foreach ($spec->wiring as $capability => $def) {
            $parts["wiring.{$capability}"] = $def;
        }

        foreach ($parts as $label => $part) {
            if (! is_array($part) || ! array_key_exists('when', $part)) {
                continue;
            }
            if (! is_string($part['when']) || $part['when'] === '') {
                $errors[] = "{$label}.when must be a condition.";

                continue;
            }
            try {
                $this->evaluator->validate($part['when']);
            } catch (InvalidArgumentException $e) {
                $errors[] = "{$label}.when: {$e->getMessage()}";

                continue;
            }
            if (preg_match('/(?:^|[\s!&])(?:cluster|requires)\./', (string) preg_replace('/\'[^\']*\'|"[^"]*"/', '', $part['when'])) === 1) {
                $errors[] = "{$label}.when can only read inputs.";
            }
        }
    }

    /**
     * The first host is the one the app is installed on. A later host can be:
     *
     * - `subdomain: true`: `<prefix>.<first host>`, reserved for this instance.
     * - `service: <component>`: served by that component's Service instead of the first one's.
     * - `when: <expression>`: given an Ingress only while the expression holds.
     *
     * Any host may list `middlewares:`, the names of Traefik Middlewares the app's own manifests
     * ship. LaraKube adds them to that host's Ingress after its own VPN-only and SSO middlewares.
     *
     * @param  list<string>  $errors
     */
    private function validateHosts(AppSpec $spec, array &$errors): void
    {
        $components = array_values(array_filter(array_map(
            static fn (array $component): string => (string) ($component['name'] ?? ''),
            $spec->components,
        )));
        $prefixes = [];

        foreach ($spec->hosts as $index => $host) {
            $prefix = (string) ($host['prefix'] ?? '');
            $label = $prefix !== '' ? "hosts.{$prefix}" : "hosts[{$index}]";

            if ($prefix !== '' && in_array($prefix, $prefixes, true)) {
                $errors[] = "{$label} is declared twice.";
            }
            $prefixes[] = $prefix;

            if (array_key_exists('subdomain', $host) && ! is_bool($host['subdomain'])) {
                $errors[] = "{$label}.subdomain must be true or false.";
            }
            if ($index === 0 && (($host['subdomain'] ?? false) === true || array_key_exists('when', $host))) {
                $errors[] = "{$label} is the host the app is installed on, so it can't be a subdomain or have a when: condition.";
            }
            if (($host['subdomain'] ?? false) === true && preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $prefix) !== 1) {
                $errors[] = "{$label} needs a prefix that is a valid DNS label to be a subdomain.";
            }

            if (array_key_exists('service', $host)) {
                $service = $host['service'];
                if (! is_string($service) || ! in_array($service, $components, true)) {
                    $errors[] = "{$label}.service must name one of the app's components (".implode(', ', $components).').';
                }
            }

            if (array_key_exists('middlewares', $host)) {
                $this->validateHostMiddlewares($host['middlewares'], $label, $errors);
            }

            if (array_key_exists('when', $host)) {
                if (! is_string($host['when']) || $host['when'] === '') {
                    $errors[] = "{$label}.when must be a condition.";

                    continue;
                }
                try {
                    $this->evaluator->validate($host['when']);
                } catch (InvalidArgumentException $e) {
                    $errors[] = "{$label}.when: {$e->getMessage()}";
                }
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateHostMiddlewares(mixed $middlewares, string $label, array &$errors): void
    {
        if (! is_array($middlewares) || ! array_is_list($middlewares)) {
            $errors[] = "{$label}.middlewares must be a list of Middleware names.";

            return;
        }

        foreach ($middlewares as $name) {
            if (! is_string($name) || preg_match(self::MIDDLEWARE_NAME_PATTERN, $name) !== 1) {
                $errors[] = "{$label}.middlewares entries must be names of Middlewares the app ships (lowercase letters, digits, dashes, \${name} and \${instance}), not references to other namespaces or providers.";

                continue;
            }

            if ($this->isReservedMiddlewareName($name)) {
                $errors[] = "{$label}.middlewares can't name '{$name}': LaraKube attaches its own VPN-only and SSO middlewares.";
            }
        }
    }

    /**
     * An app may ship a Traefik Middleware of one allowed type, in its own namespace, under a name
     * that isn't LaraKube's own.
     *
     * @param  array<string, mixed>  $doc
     * @param  list<string>  $errors
     */
    private function validateMiddleware(array $doc, string $file, array &$errors): ?string
    {
        if (($doc['apiVersion'] ?? null) !== 'traefik.io/v1alpha1') {
            $errors[] = "Manifest '{$file}' Middleware must use apiVersion traefik.io/v1alpha1.";
        }

        $name = $doc['metadata']['name'] ?? null;
        if (! is_string($name) || preg_match(self::MIDDLEWARE_NAME_PATTERN, $name) !== 1) {
            $errors[] = "Manifest '{$file}' Middleware needs a metadata.name of lowercase letters, digits, dashes, \${name} and \${instance}.";
            $name = null;
        } elseif ($this->isReservedMiddlewareName($name)) {
            $errors[] = "Manifest '{$file}' Middleware name '{$name}' is reserved for LaraKube's own VPN-only or SSO middleware.";
        }

        $spec = $doc['spec'] ?? null;
        $types = is_array($spec) ? array_keys($spec) : [];
        if (count($types) !== 1 || ! in_array($types[0], Vocabulary::ALLOWED_MIDDLEWARE_TYPES, true)) {
            $label = $name ?? 'unnamed';
            $errors[] = "Manifest '{$file}' Middleware '{$label}' must set exactly one of: ".implode(', ', Vocabulary::ALLOWED_MIDDLEWARE_TYPES).'.';
        }

        return $name;
    }

    private function isReservedMiddlewareName(string $name): bool
    {
        return in_array($name, Vocabulary::RESERVED_MIDDLEWARE_NAMES, true) || str_contains($name, 'vpn-only');
    }

    /**
     * `exceptions:` permits `ClusterRole`, `ClusterRoleBinding`, `DaemonSet`, and read-only
     * `hostPath` (with explicit path prefixes), strictly for platform packages.
     *
     * @param  list<string>  $errors
     */
    private function validateExceptions(AppSpec $spec, bool $community, array &$errors): void
    {
        if ($spec->exceptions === []) {
            return;
        }

        if ($community) {
            $errors[] = 'Community app releases may never declare "exceptions:".';
        }

        if (! $spec->isPlatformPackage()) {
            $errors[] = 'Only platform packages (providing one of: '.implode(', ', Vocabulary::PLATFORM_CAPABILITIES).') may declare "exceptions:".';
        }

        foreach ($spec->exceptions as $index => $exception) {
            $unknown = array_diff(array_keys($exception), ['kind', 'reason', 'paths']);
            if ($unknown !== []) {
                $errors[] = "exceptions[{$index}] contains unexpected key(s): ".implode(', ', $unknown).'.';
            }

            $kind = $exception['kind'] ?? null;
            if (! is_string($kind) || ! in_array($kind, Vocabulary::ALLOWED_EXCEPTION_KINDS, true)) {
                $errors[] = "exceptions[{$index}].kind must be one of: ".implode(', ', Vocabulary::ALLOWED_EXCEPTION_KINDS).'.';
                $kind = '';
            }

            $reason = $exception['reason'] ?? null;
            if (! is_string($reason) || trim($reason) === '') {
                $errors[] = "exceptions[{$index}] must declare both kind and reason.";
            }

            if ($kind === 'hostPath') {
                $paths = $exception['paths'] ?? null;
                if (! is_array($paths) || $paths === [] || ! array_is_list($paths)) {
                    $errors[] = "exceptions[{$index}].paths must be a non-empty list of hostPath prefixes.";
                } else {
                    foreach ($paths as $p) {
                        if (! is_string($p) || ! str_starts_with($p, '/') || str_contains($p, '..') || rtrim($p, '/') === '') {
                            $errors[] = "exceptions[{$index}].paths entries must be safe absolute path prefixes (not '/').";
                        }
                    }
                }
            } elseif (array_key_exists('paths', $exception)) {
                $errors[] = "exceptions[{$index}].paths is only allowed for kind 'hostPath'.";
            }
        }
    }

    /**
     * `ports:` declares non-HTTP L4 ports exposed by a component. Ranges require `vps_only: true`
     * because managed cloud LoadBalancers cannot map port ranges.
     *
     * @param  list<string>  $errors
     */
    private function validatePorts(AppSpec $spec, array &$errors): void
    {
        if ($spec->invalidVpsOnly) {
            $errors[] = 'vps_only must be true or false.';
        }

        if ($spec->ports === []) {
            return;
        }

        if (! array_is_list($spec->ports)) {
            $errors[] = 'ports must be a list of { name, protocol, port|range, component } entries.';

            return;
        }

        $components = array_values(array_filter(array_map(
            static fn (array $component): string => (string) ($component['name'] ?? ''),
            $spec->components,
        )));

        $namesByComponent = [];
        $claimedPorts = [];

        foreach ($spec->ports as $index => $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                $errors[] = "ports[{$index}] must be a map.";

                continue;
            }

            $allowedKeys = ['name', 'protocol', 'port', 'target_port', 'component', 'range', 'preserve_client_ip'];
            $unknown = array_diff(array_keys($entry), $allowedKeys);
            if ($unknown !== []) {
                $errors[] = "ports[{$index}] contains unexpected key(s): ".implode(', ', $unknown).'.';
            }

            $name = $entry['name'] ?? null;
            if (! is_string($name) || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,13}[a-z0-9])?$/', $name) !== 1) {
                $errors[] = "ports[{$index}].name must be 1 to 15 lowercase letters, digits or dashes (a valid Kubernetes port name).";
                $name = '';
            }

            $component = $entry['component'] ?? null;
            if (! is_string($component) || ! in_array($component, $components, true)) {
                $errors[] = "ports[{$index}].component must name one of the app's components (".implode(', ', $components).').';
                $component = '';
            }

            if ($name !== '' && $component !== '') {
                if (isset($namesByComponent[$component][$name])) {
                    $errors[] = "ports[{$index}].name '{$name}' is declared twice on component '{$component}'.";
                }
                $namesByComponent[$component][$name] = true;
            }

            $protocol = $entry['protocol'] ?? null;
            if (! is_string($protocol) || ! in_array($protocol, Vocabulary::PORT_PROTOCOLS, true)) {
                $errors[] = "ports[{$index}].protocol must be one of: ".implode(', ', Vocabulary::PORT_PROTOCOLS).'.';
                $protocol = '';
            }

            if (array_key_exists('preserve_client_ip', $entry) && ! is_bool($entry['preserve_client_ip'])) {
                $errors[] = "ports[{$index}].preserve_client_ip must be true or false.";
            }

            $hasPort = array_key_exists('port', $entry) && $entry['port'] !== null;
            $hasRange = array_key_exists('range', $entry) && $entry['range'] !== null;

            if ($hasPort && $hasRange) {
                $errors[] = "ports[{$index}] cannot set both port and range.";

                continue;
            }

            if (! $hasPort && ! $hasRange) {
                $errors[] = "ports[{$index}] must set either port or range.";

                continue;
            }

            if ($hasPort) {
                $port = $entry['port'];
                if (! is_int($port) || $port < 1 || $port > 65535) {
                    $errors[] = "ports[{$index}].port must be an integer between 1 and 65535.";
                } elseif ($protocol !== '') {
                    $claimKey = "{$protocol}:{$port}";
                    if (isset($claimedPorts[$claimKey])) {
                        $errors[] = "ports[{$index}] claims {$protocol}/{$port}, which is already declared.";
                    }
                    $claimedPorts[$claimKey] = true;
                }

                if (array_key_exists('target_port', $entry) && $entry['target_port'] !== null) {
                    $targetPort = $entry['target_port'];
                    if (! is_int($targetPort) || $targetPort < 1 || $targetPort > 65535) {
                        $errors[] = "ports[{$index}].target_port must be an integer between 1 and 65535.";
                    }
                }

                continue;
            }

            if (array_key_exists('target_port', $entry) && $entry['target_port'] !== null) {
                $errors[] = "ports[{$index}].target_port cannot be used with range.";
            }

            if (! $spec->vpsOnly) {
                $errors[] = "ports[{$index}].range is only allowed when vps_only: true is set on the package.";
            }

            $range = $entry['range'];
            if (! is_string($range) || preg_match('/^(\d+)-(\d+)$/', $range, $matches) !== 1) {
                $errors[] = "ports[{$index}].range must match '<start>-<end>' (e.g. '49160-49179').";

                continue;
            }

            $start = (int) $matches[1];
            $end = (int) $matches[2];
            if ($start < 1 || $end > 65535 || $start >= $end) {
                $errors[] = "ports[{$index}].range must be an ascending port range between 1 and 65535.";

                continue;
            }

            if (($end - $start + 1) > Vocabulary::MAX_PORT_RANGE_SPAN) {
                $errors[] = "ports[{$index}].range spans more than ".Vocabulary::MAX_PORT_RANGE_SPAN.' ports.';

                continue;
            }

            if ($protocol !== '') {
                for ($p = $start; $p <= $end; $p++) {
                    $claimKey = "{$protocol}:{$p}";
                    if (isset($claimedPorts[$claimKey])) {
                        $errors[] = "ports[{$index}].range overlaps {$protocol}/{$p}, which is already declared.";
                        break;
                    }
                    $claimedPorts[$claimKey] = true;
                }
            }
        }
    }

    /**
     * `setup:` lists idempotent post-install HTTP steps executed against the app's own Service.
     *
     * @param  list<string>  $errors
     */
    private function validateSetup(AppSpec $spec, array &$errors): void
    {
        if ($spec->setup === []) {
            return;
        }

        if (! array_is_list($spec->setup)) {
            $errors[] = 'setup must be a list of { name, method, path, skip_when } entries.';

            return;
        }

        $components = array_values(array_filter(array_map(
            static fn (array $component): string => (string) ($component['name'] ?? ''),
            $spec->components,
        )));
        $secrets = array_values(array_filter(array_map(
            static fn (array $secret): string => (string) ($secret['name'] ?? $secret['key'] ?? ''),
            $spec->secrets,
        )));
        $seenNames = [];

        foreach ($spec->setup as $index => $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                $errors[] = "setup[{$index}] must be a map.";

                continue;
            }

            $allowed = ['name', 'method', 'path', 'component', 'port', 'headers', 'body', 'auth', 'skip_when', 'restart'];
            $unknown = array_diff(array_keys($entry), $allowed);
            if ($unknown !== []) {
                $errors[] = "setup[{$index}] contains unexpected key(s): ".implode(', ', $unknown).'.';
            }

            $name = $entry['name'] ?? null;
            if (! is_string($name) || preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $name) !== 1) {
                $errors[] = "setup[{$index}].name must match ^[a-z0-9][a-z0-9-]{0,62}$.";
            } elseif (isset($seenNames[$name])) {
                $errors[] = "setup[{$index}].name '{$name}' is declared twice.";
            } else {
                $seenNames[$name] = true;
            }

            $method = is_string($entry['method'] ?? null) ? strtoupper(trim($entry['method'])) : '';
            if (! in_array($method, Vocabulary::SETUP_HTTP_METHODS, true)) {
                $errors[] = "setup[{$index}].method must be one of: ".implode(', ', Vocabulary::SETUP_HTTP_METHODS).'.';
            }

            $path = $entry['path'] ?? null;
            if (! is_string($path) || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
                $errors[] = "setup[{$index}].path must be a relative path starting with '/'.";
            } else {
                $this->validateSetupStringPlaceholders($path, "setup[{$index}].path", $errors);
            }

            if (array_key_exists('component', $entry) && $entry['component'] !== null) {
                $component = $entry['component'];
                if (! is_string($component) || ! in_array($component, $components, true)) {
                    $errors[] = "setup[{$index}].component must name one of the app's components (".implode(', ', $components).').';
                }
            }

            if (array_key_exists('port', $entry) && $entry['port'] !== null) {
                $port = $entry['port'];
                if (! is_int($port) || $port < 1 || $port > 65535) {
                    $errors[] = "setup[{$index}].port must be an integer between 1 and 65535.";
                }
            }

            $hasAuth = array_key_exists('auth', $entry) && $entry['auth'] !== null;
            if (array_key_exists('headers', $entry) && $entry['headers'] !== null) {
                if (! is_array($entry['headers']) || ($entry['headers'] !== [] && array_is_list($entry['headers']))) {
                    $errors[] = "setup[{$index}].headers must be a string map.";
                } else {
                    foreach ($entry['headers'] as $hk => $hv) {
                        if (! is_string($hk) || trim($hk) === '' || ! is_scalar($hv)) {
                            $errors[] = "setup[{$index}].headers must map header names to scalar values.";
                            break;
                        }
                        if (strtolower($hk) === 'host') {
                            $errors[] = "setup[{$index}].headers may not override the Host header.";
                        }
                        if ($hasAuth && strtolower($hk) === 'authorization') {
                            $errors[] = "setup[{$index}].headers cannot set Authorization when auth is configured.";
                        }
                        $this->validateSetupStringPlaceholders((string) $hv, "setup[{$index}].headers.{$hk}", $errors);
                    }
                }
            }

            if (array_key_exists('body', $entry) && $entry['body'] !== null) {
                $this->validateSetupBodyPlaceholders($entry['body'], "setup[{$index}].body", $errors);
            }

            if ($hasAuth) {
                $this->validateSetupAuth($entry['auth'], $index, $secrets, $errors);
            }

            if (array_key_exists('restart', $entry) && ! is_bool($entry['restart'])) {
                $errors[] = "setup[{$index}].restart must be true or false. Set it to true when the app reads what the step sets only when it starts.";
            }

            if (! array_key_exists('skip_when', $entry) || ! is_array($entry['skip_when']) || array_is_list($entry['skip_when'])) {
                $errors[] = "setup[{$index}].skip_when is required so setup steps stay idempotent.";
            } else {
                $this->validateSetupSkipWhen($entry['skip_when'], $index, $errors);
            }
        }
    }

    /**
     * @param  list<string>  $secrets
     * @param  list<string>  $errors
     */
    private function validateSetupAuth(mixed $auth, int $index, array $secrets, array &$errors): void
    {
        if (! is_array($auth) || array_is_list($auth)) {
            $errors[] = "setup[{$index}].auth must be a map with 'scheme' and 'secret_key'.";

            return;
        }

        $unknown = array_diff(array_keys($auth), ['scheme', 'secret_key', 'username', 'header']);
        if ($unknown !== []) {
            $errors[] = "setup[{$index}].auth contains unexpected key(s): ".implode(', ', $unknown).'.';
        }

        $scheme = is_string($auth['scheme'] ?? null) ? strtolower(trim($auth['scheme'])) : '';
        if (! in_array($scheme, Vocabulary::SETUP_AUTH_SCHEMES, true)) {
            $errors[] = "setup[{$index}].auth.scheme must be one of: ".implode(', ', Vocabulary::SETUP_AUTH_SCHEMES).'.';
        }

        $secretKey = $auth['secret_key'] ?? null;
        if (! is_string($secretKey) || trim($secretKey) === '') {
            $errors[] = "setup[{$index}].auth.secret_key is required.";
        } elseif (! in_array($secretKey, $secrets, true)) {
            $errors[] = "setup[{$index}].auth.secret_key '{$secretKey}' is not one of the app's secrets.";
        }

        if (array_key_exists('username', $auth) && $scheme !== 'basic') {
            $errors[] = "setup[{$index}].auth.username is only used with scheme 'basic'.";
        } elseif (array_key_exists('username', $auth) && (! is_string($auth['username']) || trim($auth['username']) === '')) {
            $errors[] = "setup[{$index}].auth.username must be a non-empty string.";
        }

        if ($scheme === 'header') {
            $header = $auth['header'] ?? null;
            if (! is_string($header) || trim($header) === '') {
                $errors[] = "setup[{$index}].auth.header is required when scheme is 'header'.";
            }
        } elseif (array_key_exists('header', $auth)) {
            $errors[] = "setup[{$index}].auth.header is only used with scheme 'header'.";
        }
    }

    /**
     * @param  array<string|int, mixed>  $skipWhen
     * @param  list<string>  $errors
     */
    private function validateSetupSkipWhen(array $skipWhen, int $index, array &$errors): void
    {
        $unknown = array_diff(array_keys($skipWhen), ['method', 'path', 'body', 'status', 'json_path', 'equals', 'contains']);
        if ($unknown !== []) {
            $errors[] = "setup[{$index}].skip_when contains unexpected key(s): ".implode(', ', $unknown).'.';
        }

        $method = is_string($skipWhen['method'] ?? null) ? strtoupper(trim($skipWhen['method'])) : '';
        if (! in_array($method, Vocabulary::SETUP_HTTP_METHODS, true)) {
            $errors[] = "setup[{$index}].skip_when.method must be one of: ".implode(', ', Vocabulary::SETUP_HTTP_METHODS).'.';
        }

        $path = $skipWhen['path'] ?? null;
        if (! is_string($path) || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            $errors[] = "setup[{$index}].skip_when.path must be a relative path starting with '/'.";
        } else {
            $this->validateSetupStringPlaceholders($path, "setup[{$index}].skip_when.path", $errors);
        }

        if (array_key_exists('body', $skipWhen) && $skipWhen['body'] !== null) {
            $this->validateSetupBodyPlaceholders($skipWhen['body'], "setup[{$index}].skip_when.body", $errors);
        }

        $hasStatus = array_key_exists('status', $skipWhen) && $skipWhen['status'] !== null;
        $hasEquals = array_key_exists('equals', $skipWhen) && $skipWhen['equals'] !== null;
        $hasContains = array_key_exists('contains', $skipWhen) && $skipWhen['contains'] !== null;

        if (! $hasStatus && ! $hasEquals && ! $hasContains) {
            $errors[] = "setup[{$index}].skip_when must specify at least one matcher: status, equals, or contains.";
        }

        if ($hasStatus && (! is_int($skipWhen['status']) || $skipWhen['status'] < 100 || $skipWhen['status'] > 599)) {
            $errors[] = "setup[{$index}].skip_when.status must be an HTTP status code (100-599).";
        }

        if ($hasContains) {
            if (! is_string($skipWhen['contains']) || $skipWhen['contains'] === '') {
                $errors[] = "setup[{$index}].skip_when.contains must be a non-empty string.";
            } else {
                $this->validateSetupStringPlaceholders($skipWhen['contains'], "setup[{$index}].skip_when.contains", $errors);
            }
        }

        if (array_key_exists('json_path', $skipWhen) && $skipWhen['json_path'] !== null && (! is_string($skipWhen['json_path']) || trim($skipWhen['json_path']) === '')) {
            $errors[] = "setup[{$index}].skip_when.json_path must be a non-empty dot path.";
        }

        if ($hasEquals && is_string($skipWhen['equals'])) {
            $this->validateSetupStringPlaceholders($skipWhen['equals'], "setup[{$index}].skip_when.equals", $errors);
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateSetupBodyPlaceholders(mixed $node, string $location, array &$errors): void
    {
        if (is_string($node)) {
            $this->validateSetupStringPlaceholders($node, $location, $errors);

            return;
        }

        if (is_array($node)) {
            foreach ($node as $key => $value) {
                $this->validateSetupBodyPlaceholders($value, "{$location}.{$key}", $errors);
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateSetupStringPlaceholders(string $value, string $location, array &$errors): void
    {
        $stripped = str_replace('$${', '', $value);
        if (preg_match_all('/\$\{([^}]*)\}/', $stripped, $matches) === false) {
            return;
        }

        foreach (array_unique($matches[1]) as $token) {
            if (! $this->isAllowedPlaceholder($token)) {
                $errors[] = "{$location} uses unknown placeholder '\${{$token}}'.";
            }
        }
    }

    /**
     * `requires.app` lists capabilities the app needs from another app on the cluster
     * (`[{ provides: oidc_provider, hard: true }]`).
     *
     * @param  list<string>  $errors
     */
    private function validateAppDependencies(AppSpec $spec, array &$errors): void
    {
        if (! array_key_exists('app', $spec->requires)) {
            return;
        }

        $entries = $spec->requires['app'];
        if (! is_array($entries) || $entries === [] || ! array_is_list($entries)) {
            $errors[] = 'requires.app must be a non-empty list of { provides, hard? } entries.';

            return;
        }

        $seen = [];
        foreach ($entries as $index => $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                $errors[] = "requires.app[{$index}] must be a map with a 'provides' capability.";

                continue;
            }

            $unknown = array_diff(array_keys($entry), ['provides', 'hard']);
            if ($unknown !== []) {
                $errors[] = "requires.app[{$index}] only allows 'provides' and 'hard' (unexpected: ".implode(', ', $unknown).').';
            }

            $provides = $entry['provides'] ?? null;
            if (! is_string($provides) || ! in_array($provides, Vocabulary::PROVIDED_CAPABILITIES, true)) {
                $errors[] = "requires.app[{$index}].provides must be a known capability (".implode(', ', Vocabulary::PROVIDED_CAPABILITIES).').';
            } elseif (in_array($provides, $seen, true)) {
                $errors[] = "requires.app lists '{$provides}' twice.";
            } else {
                $seen[] = $provides;
            }

            if (array_key_exists('hard', $entry) && ! is_bool($entry['hard'])) {
                $errors[] = "requires.app[{$index}].hard must be true or false.";
            }
        }
    }

    /**
     * `provides:` tells other LaraKube CLI features what an installed app offers:
     *
     * - `container_registry`: a registry at the app's host. `username` is fixed; the password is
     *   `password_secret.key` in the app's credentials Secret.
     * - `git_forge`: a forge at the app's host; `api` names its API dialect.
     *
     * @param  list<string>  $errors
     */
    private function validateProvides(AppSpec $spec, array &$errors): void
    {
        foreach ($spec->provides as $capability => $def) {
            if (! in_array($capability, self::PROVIDED_CAPABILITIES, true)) {
                $errors[] = "provides.{$capability} is not a known capability (".implode(', ', self::PROVIDED_CAPABILITIES).').';

                continue;
            }
            if (! is_array($def)) {
                $errors[] = "provides.{$capability} must be a map.";

                continue;
            }

            if ($capability === 'container_registry') {
                if (! is_string($def['username'] ?? null) || trim($def['username']) === '') {
                    $errors[] = 'provides.container_registry.username must be a non-empty string.';
                }
                $secret = $def['password_secret'] ?? null;
                if (! is_array($secret) || ! is_string($secret['key'] ?? null) || $secret['key'] === '') {
                    $errors[] = 'provides.container_registry.password_secret.key must name a key in the app\'s credentials Secret.';
                } elseif (! in_array($secret['key'], array_map(static fn (array $s): string => (string) ($s['name'] ?? ''), $spec->secrets), true)) {
                    $errors[] = "provides.container_registry.password_secret.key '{$secret['key']}' is not one of the app's secrets.";
                }
            }

            if ($capability === 'git_forge' && ! in_array($def['api'] ?? null, self::GIT_FORGE_APIS, true)) {
                $errors[] = 'provides.git_forge.api must be one of: '.implode(', ', self::GIT_FORGE_APIS).'.';
            }
        }
    }

    /**
     * Each `files:` set names a declared component (and restart component), an absolute path, a
     * positive size limit and valid protected folder names.
     *
     * @param  list<string>  $errors
     */
    private function validateFileSets(AppSpec $spec, array &$errors): void
    {
        $components = array_map(fn ($c): string => (string) (is_array($c) ? ($c['name'] ?? '') : $c), $spec->components);

        foreach ($spec->files as $name => $def) {
            $label = "Folder set '{$name}'";
            if (! is_string($name) || preg_match(Vocabulary::FILE_SET_FOLDER_PATTERN, $name) !== 1) {
                $errors[] = 'Folder set names use letters, numbers, - and _.';

                continue;
            }
            if (! is_array($def)) {
                $errors[] = "{$label} must be a map.";

                continue;
            }

            foreach (['component', 'restart'] as $key) {
                $value = $def[$key] ?? null;
                if ($value !== null && ! in_array((string) $value, $components, true)) {
                    $errors[] = "{$label} {$key} '{$value}' is not one of the app's components.";
                }
            }

            $path = (string) ($def['path'] ?? '');
            if (! str_starts_with($path, '/') || str_contains($path, '..') || rtrim($path, '/') === '') {
                $errors[] = "{$label} needs an absolute path inside the container, not '/'.";
            }

            if (isset($def['max_size_mb']) && (! is_int($def['max_size_mb']) || $def['max_size_mb'] < 1)) {
                $errors[] = "{$label} max_size_mb must be a whole number of at least 1.";
            }

            foreach ((array) ($def['protected'] ?? []) as $folder) {
                if (! is_string($folder) || preg_match(Vocabulary::FILE_SET_FOLDER_PATTERN, $folder) !== 1) {
                    $errors[] = "{$label} protected folders use letters, numbers, - and _.";
                }
            }

            if (isset($def['url']) && (! is_string($def['url']) || ! str_starts_with($def['url'], 'https://') || ! str_contains($def['url'], '${folder}'))) {
                $errors[] = "{$label} url must be an https address containing \${folder}.";
            }
        }
    }

    /**
     * Every `secrets:` entry names a known kind, and a derived kind (argon2id, jwks, jwt) names
     * secrets declared before it, of the kind it needs.
     *
     * @param  list<string>  $errors
     */
    private function validateSecretDeclarations(AppSpec $spec, array &$errors): void
    {
        $declared = [];
        foreach ($spec->secrets as $i => $def) {
            $name = (string) ($def['name'] ?? $def['key'] ?? '');
            $kind = (string) ($def['kind'] ?? 'password');
            $label = $name !== '' ? "Secret '{$name}'" : 'Secret #'.($i + 1);

            if ($name === '') {
                $errors[] = "{$label} has no name.";

                continue;
            }
            if (isset($declared[$name])) {
                $errors[] = "{$label} is declared twice.";
            }
            if (! in_array($kind, Vocabulary::SECRET_KINDS, true)) {
                $errors[] = "{$label} has unsupported kind '{$kind}'. Use one of: ".implode(', ', Vocabulary::SECRET_KINDS).'.';

                continue;
            }

            foreach (Vocabulary::secretSources($def) as $source) {
                if (! isset($declared[$source])) {
                    $errors[] = "{$label} ({$kind}) uses '{$source}', which must be declared before it.";
                }
            }

            if ($kind === 'prefixed_token' && (! is_string($def['prefix'] ?? null) || $def['prefix'] === '')) {
                $errors[] = "{$label} (prefixed_token) needs a prefix.";
            }

            if ($kind === 'argon2id' && Vocabulary::secretSources($def) === []) {
                $errors[] = "{$label} (argon2id) needs hash_of.";
            }

            if ($kind === 'jwt') {
                $alg = strtoupper((string) ($def['alg'] ?? 'HS256'));
                $signer = (string) ($def['signed_with'] ?? '');
                if (! in_array($alg, ['HS256', 'ES256'], true)) {
                    $errors[] = "{$label} (jwt) has alg '{$alg}'. Use HS256 or ES256.";
                }
                if ($signer === '') {
                    $errors[] = "{$label} (jwt) needs signed_with.";
                } elseif (isset($declared[$signer]) && ($declared[$signer] === 'ec_keypair') !== ($alg === 'ES256')) {
                    $errors[] = "{$label} (jwt): ES256 is signed with an ec_keypair secret, HS256 with any other.";
                }
                if (isset($def['claims']) && ! is_array($def['claims'])) {
                    $errors[] = "{$label} (jwt) claims must be a map.";
                }
            }

            if ($kind === 'jwks') {
                $keys = array_map('strval', (array) ($def['keys'] ?? []));
                if ($keys === []) {
                    $errors[] = "{$label} (jwks) needs at least one key in keys.";
                }
                foreach ($keys as $key) {
                    if (isset($declared[$key]) && $declared[$key] !== 'ec_keypair') {
                        $errors[] = "{$label} (jwks) lists '{$key}' in keys, which is not an ec_keypair.";
                    }
                }
                if (! in_array($def['shape'] ?? 'set', ['set', 'list'], true)) {
                    $errors[] = "{$label} (jwks) shape must be set or list.";
                }
            }

            $declared[$name] = $kind;
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateMetadata(AppSpec $spec, bool $community, bool $requireDigests, array &$errors): void
    {
        if ($spec->schema !== 1) {
            $errors[] = "Unsupported schema '{$spec->schema}'; expected schema: 1.";
        }

        if ($spec->name === '') {
            $errors[] = 'Top-level "name" is required.';
        }

        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $spec->slug) !== 1) {
            $errors[] = "Top-level slug '{$spec->slug}' must match ^[a-z0-9][a-z0-9-]*$.";
        }

        if (preg_match('/^\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.-]+)?$/', $spec->version) !== 1) {
            $errors[] = "Version '{$spec->version}' must follow SemVer (e.g. 1.0.0).";
        }

        if ($spec->credentialsToken !== null) {
            if (preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/', $spec->credentialsToken) !== 1 || strlen($spec->credentialsToken) > 30) {
                $errors[] = "credentials_token '{$spec->credentialsToken}' must be lowercase letters, digits and dashes (at most 30), like secrets.";
            } elseif (in_array($spec->credentialsToken, self::RESERVED_SECRET_TOKENS, true)) {
                $errors[] = "credentials_token '{$spec->credentialsToken}' names a Secret LaraKube already makes for the app; pick another.";
            }
        }

        if ($spec->appVersion !== null && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$/', $spec->appVersion) !== 1) {
            $errors[] = "app_version '{$spec->appVersion}' must be the upstream app's version, like 2.47.7 (letters, digits, '.', '_', '+', '-').";
        }

        if ($spec->category === '') {
            $errors[] = 'Top-level "category" is required.';
        }

        if ($spec->description === '') {
            $errors[] = 'Top-level "description" is required.';
        }

        if ($spec->images === []) {
            $errors[] = 'At least one entry in "images" is required.';
        }

        foreach ($spec->images as $key => $image) {
            $repo = (string) ($image['repository'] ?? '');
            $tag = (string) ($image['tag'] ?? '');
            $digest = (string) ($image['digest'] ?? '');

            if ($repo === '' || $tag === '') {
                $errors[] = "Image '{$key}' must define both repository and tag.";
            }

            if ($requireDigests && preg_match('/^sha256:[a-f0-9]{64}$/', $digest) !== 1) {
                $errors[] = "Image '{$key}' must specify an immutable sha256 digest (sha256:...).";
            }
        }

        if ($spec->components === []) {
            $errors[] = 'At least one entry in "components" is required.';
        }

        if ($spec->manifests === []) {
            $errors[] = 'At least one entry in "manifests" is required.';
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateOidcWiring(AppSpec $spec, array &$errors): void
    {
        if (! $spec->hasOidc()) {
            return;
        }

        $mode = (string) ($spec->wiring['oidc']['mode'] ?? 'oidc');
        if ($mode === 'forwardauth') {
            return;
        }

        $redirectPath = $spec->oidcRedirectPath();
        if ($redirectPath === null || ! str_starts_with($redirectPath, '/')) {
            $errors[] = 'OIDC apps must declare wiring.oidc.redirect_path starting with "/" (for pre-credential Redirect URI display).';
        }
        if (array_key_exists('host', $spec->wiring['oidc'])) {
            $subdomains = array_column(array_filter($spec->hosts, fn (array $host): bool => ($host['subdomain'] ?? false) === true), 'prefix');
            if (! in_array($spec->wiring['oidc']['host'], $subdomains, true)) {
                $errors[] = 'wiring.oidc.host must be the prefix of one of the app\'s subdomain hosts. Leave it out when people sign in on the first host.';
            }
        }
        foreach (['extra_redirect_paths', 'post_logout_redirect_paths'] as $key) {
            $paths = $spec->wiring['oidc'][$key] ?? [];
            if (! is_array($paths) || ! array_is_list($paths)) {
                $errors[] = "wiring.oidc.{$key} must be a list of paths.";

                continue;
            }
            foreach ($paths as $path) {
                if (! is_string($path) || ! str_starts_with($path, '/')) {
                    $errors[] = "wiring.oidc.{$key} entries must be paths starting with \"/\".";
                }
            }
        }
        if (array_key_exists('public_client', $spec->wiring['oidc']) && ! is_bool($spec->wiring['oidc']['public_client'])) {
            $errors[] = 'wiring.oidc.public_client must be true or false.';
        }

        $roles = $spec->wiring['oidc']['rbac_roles'] ?? null;
        if ($roles === null) {
            return;
        }
        if (! is_array($roles) || $roles === [] || array_is_list($roles)) {
            $errors[] = 'wiring.oidc.rbac_roles must map each role key to a label.';

            return;
        }
        foreach ($roles as $key => $label) {
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9-]{0,62}$/', $key) !== 1 || ! str_starts_with($key, "{$spec->slug}-")) {
                $errors[] = "wiring.oidc.rbac_roles key '{$key}' must be lowercase letters, digits and dashes, starting with '{$spec->slug}-'.";
            }
            if (! is_string($label) || trim($label) === '') {
                $errors[] = "wiring.oidc.rbac_roles '{$key}' needs a label.";
            }
        }
    }

    /**
     * `requires.database.roles`: shared Postgres roles granted to the app's login. Postgres only,
     * and every name starts with `<slug>_`, so a package can't ask for `pg_*` roles or another
     * app's.
     *
     * @param  array<string, mixed>  $requirement
     * @param  list<string>  $errors
     */
    private function validateRoles(AppSpec $spec, string $key, array $requirement, array &$errors): void
    {
        $roles = $requirement['roles'];
        $postgresOnly = $key === 'postgres' || ($key === 'database' && ($requirement['engines'] ?? null) === ['postgres']);

        if (! $postgresOnly) {
            $errors[] = "requires.{$key}.roles needs Postgres only: use requires.database with engines: [postgres].";

            return;
        }
        if (! is_array($roles) || $roles === [] || ! array_is_list($roles)) {
            $errors[] = "requires.{$key}.roles must be a non-empty list of role names.";

            return;
        }

        $prefix = str_replace('-', '_', $spec->slug).'_';
        foreach ($roles as $role) {
            if (! is_string($role) || preg_match('/^[a-z][a-z0-9_]{0,62}$/', $role) !== 1 || ! str_starts_with($role, $prefix)) {
                $errors[] = "requires.{$key}.roles names are lower-case letters, digits and _, starting with '{$prefix}': ".json_encode($role).'.';
            }
        }
    }

    /**
     * `requires.database.extra`: names of more databases the app needs beside its main one. They
     * share its login. Postgres only.
     *
     * @param  array<string, mixed>  $requirement
     * @param  list<string>  $errors
     */
    private function validateExtraDatabases(string $key, array $requirement, array &$errors): void
    {
        if ($key !== 'database' || ($requirement['engines'] ?? null) !== ['postgres']) {
            $errors[] = "requires.{$key}.extra needs Postgres only: use requires.database with engines: [postgres].";

            return;
        }

        $extra = $requirement['extra'];
        if (! is_array($extra) || $extra === [] || ! array_is_list($extra)) {
            $errors[] = 'requires.database.extra must be a list of one or more database names.';

            return;
        }

        foreach ($extra as $name) {
            if (! is_string($name) || preg_match('/^[a-z][a-z0-9]{0,11}$/', $name) !== 1) {
                $errors[] = 'requires.database.extra names must be 1 to 12 lower-case letters or digits, starting with a letter: '.json_encode($name).'.';
            }
        }
        if (count(array_unique($extra, SORT_REGULAR)) !== count($extra)) {
            $errors[] = 'requires.database.extra lists a name twice.';
        }
    }

    /**
     * `requires.s3.public_url: required`: people's browsers load the app's files straight from the
     * storage, so it must have an address they can reach.
     *
     * @param  list<string>  $errors
     */
    private function validatePublicUrl(string $key, mixed $value, array &$errors): void
    {
        if ($key !== 's3') {
            $errors[] = "requires.{$key}.public_url is only for requires.s3.";

            return;
        }

        if ($value !== 'required') {
            $errors[] = "requires.s3.public_url may only be 'required'. Leave it out when the app works without a public file address.";
        }
    }

    /**
     * `requires.s3.buckets`: a list of bucket names, or `{name, public}` entries. Names are short,
     * since they sit between the app's slug and its instance in a 63-character bucket name.
     *
     * @param  list<string>  $errors
     */
    private function validateBuckets(string $key, mixed $buckets, array &$errors): void
    {
        if ($key !== 's3') {
            $errors[] = "requires.{$key}.buckets is only for requires.s3.";

            return;
        }

        if (! is_array($buckets) || ! array_is_list($buckets) || $buckets === []) {
            $errors[] = 'requires.s3.buckets must be a list of one or more buckets.';

            return;
        }

        $seen = [];
        foreach ($buckets as $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? null) : $entry;

            if (! is_string($name) || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,18}[a-z0-9])?$/', $name) !== 1) {
                $errors[] = 'requires.s3.buckets names must be 1 to 20 lower-case letters, digits or dashes: '.json_encode($name).'.';

                continue;
            }

            if (is_array($entry) && array_diff(array_keys($entry), ['name', 'public']) !== []) {
                $errors[] = "requires.s3.buckets entry '{$name}' may only set name and public.";
            }

            if (is_array($entry) && array_key_exists('public', $entry) && ! is_bool($entry['public'])) {
                $errors[] = "requires.s3.buckets entry '{$name}': public must be true or false.";
            }

            if (isset($seen[$name])) {
                $errors[] = "requires.s3.buckets lists '{$name}' twice.";
            }

            $seen[$name] = true;
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateManifests(AppSpec $spec, bool $community, array &$errors): void
    {
        if ($spec->directory === null) {
            $errors[] = 'Manifest directory path is required to validate manifests/*.yaml.';

            return;
        }

        $baseReal = realpath($spec->directory);
        if ($baseReal === false) {
            $errors[] = "App directory '{$spec->directory}' does not exist.";

            return;
        }

        foreach ($spec->requires as $key => $requirement) {
            if ((string) $key === 'app' || ! array_key_exists('engines', $requirement)) {
                continue;
            }

            $engines = $requirement['engines'];
            if ($key !== 'database') {
                $errors[] = "requires.{$key}.engines is only for requires.database.";
            } elseif (! is_array($engines) || $engines === [] || array_diff($engines, Vocabulary::DATABASE_ENGINES) !== []) {
                $errors[] = 'requires.database.engines must list one or more of: '.implode(', ', Vocabulary::DATABASE_ENGINES).'.';
            }
        }

        foreach ($spec->requires as $key => $requirement) {
            if ((string) $key === 'app') {
                continue;
            }
            if (array_key_exists('buckets', $requirement)) {
                $this->validateBuckets((string) $key, $requirement['buckets'], $errors);
            }
            if (array_key_exists('extra', $requirement)) {
                $this->validateExtraDatabases((string) $key, $requirement, $errors);
            }
            if (array_key_exists('public_url', $requirement)) {
                $this->validatePublicUrl((string) $key, $requirement['public_url'], $errors);
            }
        }

        $defaultEnvKeys = $spec->declaredDefaultEnvKeys();
        $middlewareNames = [];

        foreach ($spec->manifestFiles() as $entry) {
            $relative = $entry['file'];
            $isPatch = $entry['patch'];
            $when = $entry['when'];

            if ($relative === '') {
                $errors[] = 'Manifest entry is missing "file".';

                continue;
            }

            if ($when !== null) {
                try {
                    $this->evaluator->validate($when);
                } catch (InvalidArgumentException $e) {
                    $errors[] = "Manifest '{$relative}' has invalid when condition: {$e->getMessage()}";
                }
            }

            if (str_starts_with($relative, '/') || str_starts_with($relative, '\\') || str_contains($relative, '..')) {
                $errors[] = "Manifest path '{$relative}' must be a relative path inside the app directory.";

                continue;
            }

            $fullPath = $baseReal.'/'.$relative;
            $resolved = realpath($fullPath);
            if ($resolved === false || ! str_starts_with($resolved, $baseReal.'/')) {
                $errors[] = "Manifest file '{$relative}' does not exist inside app directory.";

                continue;
            }

            $raw = file_get_contents($resolved);
            if ($raw === false) {
                $errors[] = "Unable to read manifest '{$relative}'.";

                continue;
            }

            $this->validatePlaceholders($raw, $relative, $spec, $errors);

            if ($spec->requires !== [] && str_contains($raw, '.svc.cluster.local')) {
                $errors[] = "Manifest '{$relative}' hardcodes '.svc.cluster.local' while requires.<service> is declared; use \${requires.<service>.*} placeholders instead.";
            }

            $this->validateParsedManifestDocuments($raw, $relative, $isPatch, $community, $spec, $defaultEnvKeys, $errors, $middlewareNames);
        }

        foreach ($spec->hosts as $index => $host) {
            $prefix = (string) ($host['prefix'] ?? '');
            $label = $prefix !== '' ? "hosts.{$prefix}" : "hosts[{$index}]";
            foreach ($spec->hostMiddlewares($index) as $name) {
                if (! in_array($name, $middlewareNames, true)) {
                    $errors[] = "{$label}.middlewares names '{$name}', but no manifest ships a Middleware by that name.";
                }
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validatePlaceholders(string $raw, string $file, AppSpec $spec, array &$errors): void
    {
        // An input with `env` is stored in the app's custom env and never saved with its inputs, so a
        // manifest can't read it as a placeholder: a reinstall would render it empty.
        $envInputs = [];
        foreach ($spec->inputs as $input) {
            if (is_string($input['key'] ?? null) && is_string($input['env'] ?? null) && $input['env'] !== '') {
                $envInputs[$input['key']] = $input['env'];
            }
        }

        // `$${...}` is a literal `${...}` in the output, not a placeholder.
        $raw = str_replace('$${', '', $raw);
        if (preg_match_all('/\$\{([^}]*)\}/', $raw, $matches) === false) {
            return;
        }

        foreach (array_unique($matches[1]) as $token) {
            if (! $this->isAllowedPlaceholder($token)) {
                $errors[] = "Manifest '{$file}' uses unknown placeholder '\${{$token}}'.";
            } elseif (str_starts_with($token, 'requires.database.extra.') && ! in_array(substr($token, 24), $spec->extraDatabases(), true)) {
                $errors[] = "Manifest '{$file}' uses '\${{$token}}', but requires.database.extra doesn't list it.";
            } elseif (str_starts_with($token, 'input:') && isset($envInputs[substr($token, 6)])) {
                $key = substr($token, 6);
                $errors[] = "Manifest '{$file}' uses '\${{$token}}', but input '{$key}' goes to env key {$envInputs[$key]}: read it from the app's custom env instead.";
            }
        }
    }

    private function isAllowedPlaceholder(string $token): bool
    {
        if (in_array($token, self::FIXED_PLACEHOLDERS, true)) {
            return true;
        }

        return preg_match('/^hosts\.[a-z0-9-]+$/', $token) === 1
            || preg_match('/^image:[A-Za-z0-9_.-]+$/', $token) === 1
            || preg_match('/^input:[A-Za-z0-9_.-]+$/', $token) === 1
            || preg_match('/^secret:[A-Za-z0-9_.-]+\.name$/', $token) === 1
            || preg_match('/^volume:[A-Za-z0-9_.-]+\.(?:name|size)$/', $token) === 1
            || preg_match('/^requires\.[a-z0-9_]+\.(?:host|port|database|user|password_secret_name|password_secret_key|ssl_mode|ssl_enabled|url|internal_url|public_url|bucket|db_index|region|credentials_secret|access_key_key|secret_key_key|engine|index_prefix)$/', $token) === 1
            || preg_match('/^requires\.s3\.buckets\.[a-z0-9-]+$/', $token) === 1
            || preg_match('/^requires\.database\.extra\.[a-z0-9]+$/', $token) === 1
            || preg_match('/^wiring\.(?:vpn|forward_auth)\.middleware$/', $token) === 1
            || preg_match('/^components\.[A-Za-z0-9_.-]+\.(?:memory|cpu)$/', $token) === 1;
    }

    /**
     * @param  list<string>  $defaultEnvKeys
     * @param  list<string>  $errors
     * @param  list<string>  $middlewareNames  the Middlewares the manifests ship, by name
     */
    private function validateParsedManifestDocuments(
        string $raw,
        string $file,
        bool $isPatch,
        bool $community,
        AppSpec $spec,
        array $defaultEnvKeys,
        array &$errors,
        array &$middlewareNames = [],
    ): void {
        $sanitized = preg_replace('/^(\s*)\$\{(labels_yaml|ingress\.annotations_yaml)\}\s*$/m', '$1__$2__: true', $raw) ?? $raw;
        $sanitized = preg_replace('/:\s*(\$\{[^}]+\})(\s*(?:#.*)?)$/m', ': "$1"$2', $sanitized) ?? $sanitized;

        foreach (preg_split('/^---\s*$/m', $sanitized) ?: [] as $index => $docYaml) {
            if (trim($docYaml) === '') {
                continue;
            }

            try {
                $doc = Yaml::parse($docYaml);
            } catch (ParseException $e) {
                $errors[] = "Manifest '{$file}' document #{$index} is invalid YAML: {$e->getMessage()}";

                continue;
            }

            if (! is_array($doc)) {
                continue;
            }

            $kind = (string) ($doc['kind'] ?? '');
            if ($kind === '') {
                $errors[] = "Manifest '{$file}' document #{$index} is missing Kubernetes kind.";

                continue;
            }

            $this->validateKindAndExceptions($kind, $file, $community, $spec, $errors);
            $this->validateNamespace($doc, $file, $errors);

            if ($kind === 'Secret') {
                $this->validateSecret($doc, $file, $errors);
            }

            if ($kind === 'Middleware') {
                $name = $this->validateMiddleware($doc, $file, $errors);
                if ($name !== null) {
                    $middlewareNames[] = $name;
                }
            }

            if (in_array($kind, ['Deployment', 'StatefulSet', 'DaemonSet', 'Job', 'CronJob'], true)) {
                $this->validateWorkloadSecurity($doc, $kind, $file, $community, $spec, $errors);
                if (in_array($kind, ['Deployment', 'StatefulSet'], true)) {
                    $this->validateEnvLayering($doc, $file, $isPatch, $defaultEnvKeys, $errors);
                }
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateKindAndExceptions(string $kind, string $file, bool $community, AppSpec $spec, array &$errors): void
    {
        if (in_array($kind, ['ClusterRole', 'ClusterRoleBinding', 'DaemonSet'], true)) {
            $exempt = ! $community && $spec->isPlatformPackage() && $this->hasExceptionForKind($spec, $kind);
            if (! $exempt) {
                $errors[] = "Manifest '{$file}' uses forbidden kind '{$kind}' without a platform exceptions entry.";
            }

            return;
        }

        if (! in_array($kind, self::ALLOWED_KINDS, true)) {
            $errors[] = "Manifest '{$file}' uses disallowed Kubernetes kind '{$kind}'.";
        }
    }

    private function hasExceptionForKind(AppSpec $spec, string $kind): bool
    {
        foreach ($spec->exceptions as $exception) {
            if (($exception['kind'] ?? null) === $kind && trim((string) ($exception['reason'] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  list<string>  $errors
     */
    private function validateNamespace(array $doc, string $file, array &$errors): void
    {
        $ns = $doc['metadata']['namespace'] ?? null;
        if ($ns === null) {
            return;
        }

        if ((string) $ns !== '${namespace}') {
            $errors[] = "Manifest '{$file}' specifies metadata.namespace '{$ns}'; must be '\${namespace}'.";
        }
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  list<string>  $errors
     */
    private function validateSecret(array $doc, string $file, array &$errors): void
    {
        foreach (['data', 'stringData'] as $field) {
            $entries = $doc[$field] ?? null;
            if (! is_array($entries) || $entries === []) {
                continue;
            }

            foreach ($entries as $key => $value) {
                $str = (string) $value;
                if (preg_match('/^\$\{secret:[^}]+\}$/', $str) !== 1) {
                    $errors[] = "Manifest '{$file}' Secret contains literal {$field}.{$key}; Secrets may never carry literal values.";
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  list<string>  $errors
     */
    private function validateWorkloadSecurity(array $doc, string $kind, string $file, bool $community, AppSpec $spec, array &$errors): void
    {
        $podSpec = $kind === 'CronJob'
            ? ($doc['spec']['jobTemplate']['spec']['template']['spec'] ?? [])
            : ($doc['spec']['template']['spec'] ?? []);

        if (! is_array($podSpec)) {
            return;
        }

        if (($podSpec['hostNetwork'] ?? false) === true) {
            $errors[] = "Manifest '{$file}' sets hostNetwork: true, which is forbidden.";
        }

        if (($podSpec['hostPID'] ?? false) === true) {
            $errors[] = "Manifest '{$file}' sets hostPID: true, which is forbidden.";
        }

        $hostPathAllowed = ! $community && $spec->isPlatformPackage() && $this->hasExceptionForKind($spec, 'hostPath');
        $allowedPrefixes = $hostPathAllowed ? $spec->allowedHostPathPrefixes() : [];
        $hostPathVolumes = [];

        foreach ((array) ($podSpec['volumes'] ?? []) as $volume) {
            if (! is_array($volume) || ! array_key_exists('hostPath', $volume)) {
                continue;
            }

            if (! $hostPathAllowed) {
                $errors[] = "Manifest '{$file}' uses hostPath volume, which is forbidden.";

                continue;
            }

            $volName = is_string($volume['name'] ?? null) ? $volume['name'] : '';
            $volPath = is_string($volume['hostPath']['path'] ?? null) ? trim($volume['hostPath']['path']) : '';
            if ($volPath === '' || ! str_starts_with($volPath, '/') || str_contains($volPath, '..') || ! $this->pathMatchesAllowedPrefixes($volPath, $allowedPrefixes)) {
                $errors[] = "Manifest '{$file}' hostPath '{$volPath}' is not covered by an allowed exceptions[].paths prefix.";
            }
            if ($volName !== '') {
                $hostPathVolumes[] = $volName;
            }
        }

        foreach (['containers', 'initContainers'] as $group) {
            foreach ((array) ($podSpec[$group] ?? []) as $container) {
                if (! is_array($container)) {
                    continue;
                }
                if (($container['securityContext']['privileged'] ?? false) === true) {
                    $errors[] = "Manifest '{$file}' sets securityContext.privileged: true, which is forbidden.";
                }
                $containerName = (string) ($container['name'] ?? 'unnamed');
                foreach ((array) ($container['ports'] ?? []) as $port) {
                    if (is_array($port) && array_key_exists('hostPort', $port) && $port['hostPort'] !== null) {
                        $errors[] = "Manifest '{$file}' sets hostPort on container '{$containerName}'; declare public ports under top-level ports: in app.yaml instead.";
                    }
                }
                foreach ((array) ($container['volumeMounts'] ?? []) as $mount) {
                    $mountName = is_array($mount) && is_string($mount['name'] ?? null) ? $mount['name'] : '';
                    if ($mountName !== '' && in_array($mountName, $hostPathVolumes, true) && ($mount['readOnly'] ?? false) !== true) {
                        $errors[] = "Manifest '{$file}' mounts hostPath volume '{$mountName}' without readOnly: true; only read-only hostPath mounts are permitted.";
                    }
                }
            }
        }
    }

    /** @param  list<string>  $prefixes */
    private function pathMatchesAllowedPrefixes(string $path, array $prefixes): bool
    {
        $normalized = rtrim($path, '/');
        foreach ($prefixes as $prefix) {
            $cleanPrefix = rtrim($prefix, '/');
            if ($normalized === $cleanPrefix || str_starts_with($normalized, $cleanPrefix.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Enforces Refusal 7 (envFrom custom overlay order) and Refusal 8 (no Layer 1 overlap inline).
     *
     * @param  array<string, mixed>  $doc
     * @param  list<string>  $defaultEnvKeys
     * @param  list<string>  $errors
     */
    private function validateEnvLayering(array $doc, string $file, bool $isPatch, array $defaultEnvKeys, array &$errors): void
    {
        $containers = $doc['spec']['template']['spec']['containers'] ?? [];
        if (! is_array($containers) || $containers === []) {
            return;
        }

        $isPrimaryWorkload = ! $isPatch && (string) ($doc['metadata']['name'] ?? '') === '${name}';

        if ($isPrimaryWorkload && is_array($containers[0] ?? null)) {
            $envFrom = (array) ($containers[0]['envFrom'] ?? []);
            $defaultsIdx = null;
            $customCmIdx = null;
            $customSecretIdx = null;

            foreach ($envFrom as $idx => $ref) {
                if (! is_array($ref)) {
                    continue;
                }
                if (($ref['configMapRef']['name'] ?? null) === '${defaults_configmap}') {
                    $defaultsIdx = $idx;
                }
                if (($ref['configMapRef']['name'] ?? null) === '${custom_env_configmap}') {
                    $customCmIdx = $idx;
                }
                if (($ref['secretRef']['name'] ?? null) === '${custom_env_secret}') {
                    $customSecretIdx = $idx;
                }
            }

            if ($customCmIdx === null || $customSecretIdx === null) {
                $errors[] = "Manifest '{$file}' primary container must mount \${custom_env_configmap} and \${custom_env_secret} in envFrom.";
            }

            if ($defaultEnvKeys !== [] && ($defaultsIdx === null || ($customCmIdx !== null && $defaultsIdx > $customCmIdx) || ($customSecretIdx !== null && $defaultsIdx > $customSecretIdx))) {
                $errors[] = "Manifest '{$file}' must mount \${defaults_configmap} in envFrom before \${custom_env_configmap} and \${custom_env_secret}.";
            }
        }

        if ($defaultEnvKeys !== []) {
            foreach ($containers as $container) {
                if (! is_array($container)) {
                    continue;
                }
                foreach ((array) ($container['env'] ?? []) as $envVar) {
                    $varName = is_array($envVar) ? (string) ($envVar['name'] ?? '') : '';
                    if ($varName !== '' && in_array($varName, $defaultEnvKeys, true)) {
                        $errors[] = "Manifest '{$file}' defines '{$varName}' inline in env:, which shadows Layer 1 settings/env and blocks custom overrides.";
                    }
                }
            }
        }
    }
}
