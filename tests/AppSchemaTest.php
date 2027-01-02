<?php

use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;

function writeTempApp(string $appYaml, array $manifests): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);
    file_put_contents("{$base}/app.yaml", $appYaml);
    foreach ($manifests as $name => $content) {
        file_put_contents("{$base}/{$name}", $content);
    }

    // Keep directory alive for the duration of the test run via static pool.
    static $pool = [];
    $pool[] = $dir;

    return $base;
}

function validDigest(): string
{
    return 'sha256:'.str_repeat('a', 64);
}

function minimalValidAppYaml(array $overrides = []): string
{
    $digest = validDigest();
    $slug = $overrides['slug'] ?? 'sample';
    $exceptions = $overrides['exceptions'] ?? '';
    $extra = $overrides['extra'] ?? '';

    return <<<YAML
schema: 1
name: Sample App
slug: {$slug}
version: 1.0.0
category: utility
description: Minimal sample app
images:
  app:
    repository: example/app
    tag: 1.0.0
    digest: {$digest}
components:
  - name: {$slug}
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
manifests:
  - file: manifests/shared.yaml
{$exceptions}{$extra}
YAML;
}

function minimalValidManifest(): string
{
    return <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
    spec:
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML;
}

test('validates a well-formed app definition with OIDC and settings', function (): void {
    $yaml = minimalValidAppYaml([
        'slug' => 'photon',
        'extra' => <<<'YAML'
settings:
  - key: PHOTON_TASK_TIMEOUT
    label: Task Timeout
    help: Seconds per task
    type: number
    default: "300"
wiring:
  oidc:
    redirect_path: /auth/callback
YAML,
    ]);

    $manifest = <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  selector:
    matchLabels:
      app: ${name}
  template:
    spec:
      containers:
        - name: photon
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${defaults_configmap}
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: PHOTON_HOST
              value: ${host}
YAML;

    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    expect($result->isValid())->toBeTrue($result->errors === [] ? '' : implode("\n", $result->errors));
});

test('refuses un-digested images when requireDigests is enabled', function (): void {
    $yaml = str_replace('digest: '.validDigest(), 'digest: ""', minimalValidAppYaml());
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);

    $schema = new AppSchema;
    $spec = AppSpec::fromDirectory($dir);

    expect($schema->validate($spec)->isValid())->toBeFalse()
        ->and($schema->validate($spec, requireDigests: false)->isValid())->toBeTrue();
});

test('refuses hostPath, hostNetwork, hostPID, and privileged containers', function (string $badBlock, string $expectedError): void {
    $manifest = <<<YAML
apiVersion: apps/v1
kind: Deployment
metadata:
  name: \${name}
  namespace: \${namespace}
spec:
  template:
    spec:
{$badBlock}
YAML;

    $dir = writeTempApp(minimalValidAppYaml(), ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    expect($result->isValid())->toBeFalse()
        ->and(implode("\n", $result->errors))->toContain($expectedError);
})->with([
    'hostNetwork' => [
        <<<'YAML'
      hostNetwork: true
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML,
        'hostNetwork: true',
    ],
    'hostPID' => [
        <<<'YAML'
      hostPID: true
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML,
        'hostPID: true',
    ],
    'hostPath' => [
        <<<'YAML'
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
      volumes:
        - name: host
          hostPath:
            path: /var/run/docker.sock
YAML,
        'hostPath',
    ],
    'privileged' => [
        <<<'YAML'
      containers:
        - name: app
          image: ${image:app}
          securityContext:
            privileged: true
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML,
        'securityContext.privileged: true',
    ],
]);

test('refuses ClusterRoleBinding unless platform package declares official exception and never for community', function (): void {
    $crb = <<<'YAML'
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRoleBinding
metadata:
  name: sample-binding
YAML;

    $withoutException = writeTempApp(minimalValidAppYaml(), ['manifests/shared.yaml' => $crb]);
    $nonPlatformWithException = writeTempApp(minimalValidAppYaml([
        'exceptions' => <<<'YAML'
exceptions:
  - kind: ClusterRoleBinding
    reason: Read-only dashboard RBAC binding required for cluster view.
YAML,
    ]), ['manifests/shared.yaml' => $crb]);
    $platformWithException = writeTempApp(minimalValidAppYaml([
        'exceptions' => <<<'YAML'
provides:
  kubernetes_login: {}
exceptions:
  - kind: ClusterRoleBinding
    reason: Read-only dashboard RBAC binding required for cluster view.
YAML,
    ]), ['manifests/shared.yaml' => $crb]);

    $schema = new AppSchema;

    expect($schema->validate(AppSpec::fromDirectory($withoutException))->isValid())->toBeFalse()
        ->and($schema->validate(AppSpec::fromDirectory($nonPlatformWithException), community: false)->isValid())->toBeFalse()
        ->and($schema->validate(AppSpec::fromDirectory($platformWithException), community: false)->isValid())->toBeTrue()
        ->and($schema->validate(AppSpec::fromDirectory($platformWithException), community: true)->isValid())->toBeFalse();
});

test('refuses hardcoded namespace, literal Secrets, and disallowed kinds', function (): void {
    $manifest = <<<'YAML'
apiVersion: v1
kind: ConfigMap
metadata:
  name: bad-cm
  namespace: kube-system
data:
  a: b
---
apiVersion: v1
kind: Secret
metadata:
  name: bad-secret
  namespace: ${namespace}
stringData:
  password: supersecretliteral
---
apiVersion: apiextensions.k8s.io/v1
kind: CustomResourceDefinition
metadata:
  name: foo.example.com
YAML;

    $dir = writeTempApp(minimalValidAppYaml(), ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));
    $joined = implode("\n", $result->errors);

    expect($result->isValid())->toBeFalse()
        ->and($joined)->toContain('kube-system')
        ->and($joined)->toContain('literal stringData.password')
        ->and($joined)->toContain('CustomResourceDefinition');
});

test('refuses missing custom envFrom refs and Layer 1 overlap in inline env', function (): void {
    $yaml = minimalValidAppYaml([
        'extra' => <<<'YAML'
env:
  TZ: UTC
YAML,
    ]);

    $manifest = <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  template:
    spec:
      containers:
        - name: app
          image: ${image:app}
          env:
            - name: TZ
              value: America/New_York
YAML;

    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));
    $joined = implode("\n", $result->errors);

    expect($result->isValid())->toBeFalse()
        ->and($joined)->toContain('${custom_env_configmap}')
        ->and($joined)->toContain('${defaults_configmap}')
        ->and($joined)->toContain("defines 'TZ' inline");
});

test('refuses hardcoded svc.cluster.local when requires.postgres is declared and unknown placeholders', function (): void {
    $yaml = minimalValidAppYaml([
        'extra' => <<<'YAML'
requires:
  postgres:
    source: commons
YAML,
    ]);

    $manifest = <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  template:
    spec:
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: DB_HOST
              value: postgres.larakube-plex.svc.cluster.local
            - name: BAD_PH
              value: ${unknown.magic}
YAML;

    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));
    $joined = implode("\n", $result->errors);

    expect($result->isValid())->toBeFalse()
        ->and($joined)->toContain('.svc.cluster.local')
        ->and($joined)->toContain('${unknown.magic}');
});

test('requires redirect_path when OIDC wiring is configured', function (): void {
    $yaml = minimalValidAppYaml([
        'extra' => <<<'YAML'
wiring:
  oidc:
    required: true
YAML,
    ]);

    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    expect($result->isValid())->toBeFalse()
        ->and(implode("\n", $result->errors))->toContain('redirect_path');
});

test('requires.database.engines lists known engines only, and only under database', function (string $requires, ?string $error): void {
    $dir = writeTempApp(minimalValidAppYaml(['extra' => "requires:\n{$requires}\n"]), ['manifests/shared.yaml' => minimalValidManifest()]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    if ($error === null) {
        expect(array_filter($result->errors, fn (string $e): bool => str_contains($e, 'engines')))->toBeEmpty();

        return;
    }

    expect(implode("\n", $result->errors))->toContain($error);
})->with([
    'known engines' => ["  database:\n    engines: [postgres, mysql, sqlite]", null],
    'unknown engine' => ["  database:\n    engines: [postgres, oracle]", 'requires.database.engines must list one or more of: postgres, mysql, mariadb, sqlite.'],
    'empty list' => ["  database:\n    engines: []", 'requires.database.engines must list one or more of'],
    'not under database' => ["  postgres:\n    engines: [postgres]", 'requires.postgres.engines is only for requires.database.'],
]);

test('a when guard can read what the Commons gave the app', function (): void {
    $yaml = minimalValidAppYaml(['extra' => "requires:\n  database:\n    engines: [postgres, mysql]\n"]);
    $yaml = str_replace("manifests:\n  - file: manifests/shared.yaml", "manifests:\n  - file: manifests/shared.yaml\n  - file: manifests/mysql.yaml\n    patch: true\n    when: requires.database.engine == 'mysql'", $yaml);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest(), 'manifests/mysql.yaml' => minimalValidManifest()]);

    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    expect(array_filter($result->errors, fn (string $e): bool => str_contains($e, 'when condition')))->toBeEmpty();
});

/** The validation errors for `requires.<key>.buckets:` with the given YAML, on an otherwise valid app. */
function appSchemaBucketErrors(string $buckets, string $key = 's3'): string
{
    $yaml = minimalValidAppYaml(['extra' => "requires:\n  {$key}:\n    buckets:\n{$buckets}\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);

    return implode("\n", (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors);
}

test('requires.s3.buckets accepts names, and {name, public} entries', function (string $buckets): void {
    expect(appSchemaBucketErrors($buckets))->not->toContain('buckets');
})->with([
    'plain names' => ["      - storage\n      - uploads"],
    'public entry' => ["      - name: public\n        public: true\n      - name: private\n        public: false"],
    'longest allowed name' => ['      - abcdefghijklmnopqrst'],
]);

test('requires.s3.buckets is only for requires.s3', function (): void {
    expect(appSchemaBucketErrors('      - storage', 'database'))->toContain('requires.database.buckets is only for requires.s3.');
});

test('requires.s3.buckets rejects the wrong shape, names and entry keys', function (string $buckets, string $error): void {
    expect(appSchemaBucketErrors($buckets))->toContain($error);
})->with([
    'not a list (a map)' => ['      name: storage', 'requires.s3.buckets must be a list of one or more buckets.'],
    'empty list' => ['      []', 'requires.s3.buckets must be a list of one or more buckets.'],
    'upper-case name' => ['      - Bad_Name', 'requires.s3.buckets names must be 1 to 20 lower-case letters, digits or dashes'],
    'name too long (21 characters)' => ['      - abcdefghijklmnopqrstu', 'requires.s3.buckets names must be 1 to 20 lower-case letters, digits or dashes'],
    'name ends in a dash' => ['      - bucket-', 'requires.s3.buckets names must be 1 to 20 lower-case letters, digits or dashes'],
    'unknown entry key' => ["      - name: public\n        public: true\n        versioning: true", "requires.s3.buckets entry 'public' may only set name and public."],
    'non-bool public' => ["      - name: public\n        public: 'yes'", "requires.s3.buckets entry 'public': public must be true or false."],
    'duplicate name' => ["      - private\n      - private", "requires.s3.buckets lists 'private' twice."],
]);

test('requires.s3.public_url says the app needs a public file address', function (): void {
    $yaml = minimalValidAppYaml(['extra' => "requires:\n  s3:\n    public_url: required\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);

    expect((new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors)->toBe([])
        ->and(AppSpec::fromDirectory($dir)->requiresPublicFileAddress())->toBeTrue()
        ->and(AppSpec::fromYaml(minimalValidAppYaml(['extra' => "requires:\n  s3:\n    source: commons\n"]))->requiresPublicFileAddress())->toBeFalse();
});

test('requires.s3.public_url rejects other values and other services', function (string $extra, string $error): void {
    $dir = writeTempApp(minimalValidAppYaml(['extra' => $extra]), ['manifests/shared.yaml' => minimalValidManifest()]);

    expect(implode("\n", (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors))->toContain($error);
})->with([
    'true' => ["requires:\n  s3:\n    public_url: true\n", "requires.s3.public_url may only be 'required'."],
    'on a database' => ["requires:\n  database:\n    engines: [postgres]\n    public_url: required\n", 'requires.database.public_url is only for requires.s3.'],
]);

test('a manifest may use ${requires.s3.buckets.<name>} for a declared bucket', function (): void {
    $manifest = <<<'YAML'
apiVersion: v1
kind: ConfigMap
metadata:
  name: ${name}-files
  namespace: ${namespace}
data:
  bucket: ${requires.s3.buckets.private}
YAML;
    $yaml = minimalValidAppYaml(['extra' => "requires:\n  s3:\n    buckets:\n      - name: private\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => $manifest]);

    $errors = (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors;

    expect(array_filter($errors, fn (string $e): bool => str_contains($e, 'private')))->toBeEmpty();
});

/** The validation errors for an otherwise valid app with this `requires:` and manifest value. */
function appSchemaExtraDatabaseErrors(string $requires, string $value = 'none'): string
{
    $manifest = "apiVersion: v1\nkind: ConfigMap\nmetadata:\n  name: \${name}-db\n  namespace: \${namespace}\ndata:\n  extra: {$value}\n";
    $dir = writeTempApp(minimalValidAppYaml(['extra' => "requires:\n{$requires}\n"]), ['manifests/shared.yaml' => $manifest]);

    return implode("\n", (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors);
}

test('requires.database.extra gives an app more databases, named after it', function (): void {
    $spec = AppSpec::fromYaml(minimalValidAppYaml(['extra' => "requires:\n  database:\n    engines: [postgres]\n    extra: [auth, logs]\n"]));

    expect(appSchemaExtraDatabaseErrors("  database:\n    engines: [postgres]\n    extra: [auth]", '${requires.database.extra.auth}'))->toBe('')
        ->and($spec->extraDatabases())->toBe(['auth', 'logs'])
        ->and($spec->commonsExtraDatabase('chat-example-com', 'auth'))->toBe('sample_auth_chat_example_com')
        ->and($spec->commonsExtraDatabase('', 'auth'))->toBe('sample_auth')
        ->and(AppSpec::fromYaml(minimalValidAppYaml())->extraDatabases())->toBe([]);
});

test('requires.database.extra rejects other engines, wrong shapes and names nobody declared', function (string $requires, string $value, string $error): void {
    expect(appSchemaExtraDatabaseErrors($requires, $value))->toContain($error);
})->with([
    'another engine offered' => ["  database:\n    engines: [postgres, mysql]\n    extra: [auth]", 'none', 'requires.database.extra needs Postgres only'],
    'on another service' => ["  redis:\n    extra: [auth]", 'none', 'requires.redis.extra needs Postgres only'],
    'empty list' => ["  database:\n    engines: [postgres]\n    extra: []", 'none', 'must be a list of one or more database names'],
    'bad name' => ["  database:\n    engines: [postgres]\n    extra: [Bad-Name]", 'none', 'names must be 1 to 12 lower-case letters or digits'],
    'twice' => ["  database:\n    engines: [postgres]\n    extra: [auth, auth]", 'none', 'lists a name twice'],
    'undeclared placeholder' => ["  database:\n    engines: [postgres]\n    extra: [auth]", '${requires.database.extra.logs}', "requires.database.extra doesn't list it"],
]);

test('wiring.oidc.host sends people back to one of the app\'s subdomains', function (): void {
    $yaml = fn (string $host): string => minimalValidAppYaml(['extra' => "wiring:\n  oidc:\n    host: {$host}\n    redirect_path: /callback\n"]);
    $withHost = $yaml('auth');

    expect(AppSpec::fromYaml($withHost)->oidcHost('chat.example.com'))->toBe('auth.chat.example.com')
        ->and(AppSpec::fromYaml(minimalValidAppYaml())->oidcHost('chat.example.com'))->toBe('chat.example.com');

    $dir = writeTempApp($withHost, ['manifests/shared.yaml' => minimalValidManifest()]);
    expect(implode("\n", (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors))->toContain("wiring.oidc.host must be the prefix of one of the app's subdomain hosts");
});

test('wiring.oidc.rbac_roles maps keys prefixed with the slug to labels', function (string $roles, ?string $error): void {
    $yaml = minimalValidAppYaml(['extra' => "wiring:\n  oidc:\n    redirect_path: /auth/callback\n    rbac_roles:\n{$roles}\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));
    $roleErrors = array_values(array_filter($result->errors, fn (string $e): bool => str_contains($e, 'rbac_roles')));

    if ($error === null) {
        expect($roleErrors)->toBeEmpty()
            ->and(AppSpec::fromDirectory($dir)->oidcRbacRoles())->toBe(['sample-user' => 'Can sign in']);

        return;
    }
    expect(implode("\n", $roleErrors))->toContain($error);
})->with([
    'valid' => ['      sample-user: Can sign in', null],
    'another app\'s role' => ['      grafana-admin: Admin', "must be lowercase letters, digits and dashes, starting with 'sample-'"],
    'uppercase' => ['      sample-Admin: Admin', 'starting with'],
    'no label' => ["      sample-user: ''", 'needs a label'],
    'a list' => ['      - sample-user', 'must map each role key to a label'],
]);

test('a later host may be a subdomain served by another component while a condition holds', function (string $hosts, ?string $error): void {
    $yaml = minimalValidAppYaml(['extra' => "hosts:\n{$hosts}\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $hostErrors = array_values(array_filter(
        (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors,
        fn (string $e): bool => str_starts_with($e, 'hosts'),
    ));

    if ($error === null) {
        expect($hostErrors)->toBeEmpty();

        return;
    }
    expect(implode("\n", $hostErrors))->toContain($error);
})->with([
    'valid' => ["  - prefix: app\n    port: 80\n  - prefix: office\n    port: 9980\n    subdomain: true\n    service: sample\n    when: inputs.office", null],
    'first host as subdomain' => ["  - prefix: app\n    port: 80\n    subdomain: true", 'is the host the app is installed on'],
    'first host with when' => ["  - prefix: app\n    port: 80\n    when: inputs.office", 'is the host the app is installed on'],
    'unknown component' => ["  - prefix: app\n    port: 80\n  - prefix: office\n    service: nope", 'must name one of the app\'s components (sample)'],
    'bad condition' => ["  - prefix: app\n    port: 80\n  - prefix: office\n    when: rm -rf", 'hosts.office.when:'],
    'subdomain not a boolean' => ["  - prefix: app\n    port: 80\n  - prefix: office\n    subdomain: yes-please", 'subdomain must be true or false'],
    'not a DNS label' => ["  - prefix: app\n    port: 80\n  - prefix: Office_Docs\n    subdomain: true", 'valid DNS label'],
    'declared twice' => ["  - prefix: app\n    port: 80\n  - prefix: app\n    port: 81", 'hosts.app is declared twice'],
]);

test('requires.app declares hard and soft capability dependencies and rejects invalid entries', function (string $requiresApp, ?string $error): void {
    $yaml = minimalValidAppYaml(['extra' => "requires:\n  app:\n{$requiresApp}\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $spec = AppSpec::fromDirectory($dir);
    $appErrors = array_values(array_filter(
        (new AppSchema)->validate($spec)->errors,
        fn (string $e): bool => str_starts_with($e, 'requires.app'),
    ));

    if ($error === null) {
        expect($appErrors)->toBeEmpty()
            ->and($spec->appDependencies())->toBe([
                ['provides' => 'oidc_provider', 'hard' => true],
                ['provides' => 'jmap', 'hard' => false],
            ]);

        return;
    }

    expect(implode("\n", $appErrors))->toContain($error);
})->with([
    'valid hard and soft' => ["    - provides: oidc_provider\n      hard: true\n    - provides: jmap\n      hard: false", null],
    'unknown capability' => ["    - provides: magic_bus\n      hard: true", 'must be a known capability'],
    'non-bool hard' => ["    - provides: oidc_provider\n      hard: 'yes'", 'hard must be true or false'],
    'unexpected key' => ["    - provides: oidc_provider\n      extra: nope", "only allows 'provides' and 'hard'"],
    'duplicate capability' => ["    - provides: oidc_provider\n    - provides: oidc_provider\n      hard: false", "lists 'oidc_provider' twice"],
    'not a list' => ['      provides: oidc_provider', 'must be a non-empty list'],
    'string item' => ['    - zitadel', 'must be a map'],
]);

test('requiresPreBootOidc returns true when wiring.oidc is paired with hard oidc_provider dependency', function (): void {
    $yaml = minimalValidAppYaml(['extra' => <<<'YAML'
requires:
  app:
    - provides: oidc_provider
      hard: true
wiring:
  oidc:
    redirect_path: /auth/oidc.callback
YAML]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $spec = AppSpec::fromDirectory($dir);

    expect($spec->requiresPreBootOidc())->toBeTrue()
        ->and((new AppSchema)->validate($spec)->errors)->toBeEmpty();
});

test('ports accepts single TCP/UDP ports, target_port, preserve_client_ip, and vps_only ranges', function (): void {
    $yaml = minimalValidAppYaml(['extra' => <<<'YAML'
vps_only: true
ports:
  - name: rtc-tcp
    protocol: tcp
    port: 7881
    component: sample
  - name: rtc-udp
    protocol: udp
    port: 7882
    target_port: 17882
    component: sample
    preserve_client_ip: true
  - name: relay
    protocol: udp
    range: "49160-49179"
    component: sample
YAML]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $spec = AppSpec::fromDirectory($dir);

    expect((new AppSchema)->validate($spec)->errors)->toBeEmpty()
        ->and($spec->requiresVps())->toBeTrue()
        ->and($spec->hasPortRanges())->toBeTrue()
        ->and($spec->firewallPortSpecs())->toBe([
            ['ports' => '7881', 'protocol' => 'tcp'],
            ['ports' => '7882', 'protocol' => 'udp'],
            ['ports' => '49160-49179', 'protocol' => 'udp'],
        ])
        ->and($spec->declaredPorts()[1])->toMatchArray([
            'name' => 'rtc-udp',
            'protocol' => 'udp',
            'port' => 7882,
            'target_port' => 17882,
            'preserve_client_ip' => true,
        ]);
});

test('ports rejects invalid entries and hostPort in manifests', function (string $extra, ?string $manifestOverride, string $error): void {
    $yaml = minimalValidAppYaml(['extra' => $extra]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => $manifestOverride ?? minimalValidManifest()]);
    $spec = AppSpec::fromDirectory($dir);
    $errors = (new AppSchema)->validate($spec)->errors;

    expect(implode("\n", $errors))->toContain($error);
})->with([
    'range without vps_only' => [
        "ports:\n  - name: relay\n    protocol: udp\n    range: \"49160-49179\"\n    component: sample",
        null,
        'only allowed when vps_only: true',
    ],
    'both port and range' => [
        "vps_only: true\nports:\n  - name: relay\n    protocol: udp\n    port: 3478\n    range: \"49160-49179\"\n    component: sample",
        null,
        'cannot set both port and range',
    ],
    'neither port nor range' => [
        "ports:\n  - name: relay\n    protocol: udp\n    component: sample",
        null,
        'must set either port or range',
    ],
    'range exceeds max span' => [
        "vps_only: true\nports:\n  - name: relay\n    protocol: udp\n    range: \"40000-40500\"\n    component: sample",
        null,
        'spans more than',
    ],
    'unknown protocol' => [
        "ports:\n  - name: relay\n    protocol: sctp\n    port: 3478\n    component: sample",
        null,
        'ports[0].protocol must be one of: tcp, udp',
    ],
    'unknown component' => [
        "ports:\n  - name: relay\n    protocol: tcp\n    port: 25\n    component: ghost",
        null,
        'ports[0].component must name one of',
    ],
    'duplicate protocol and port' => [
        "ports:\n  - name: a\n    protocol: tcp\n    port: 25\n    component: sample\n  - name: b\n    protocol: tcp\n    port: 25\n    component: sample",
        null,
        'claims tcp/25',
    ],
    'duplicate name on component' => [
        "ports:\n  - name: dup\n    protocol: tcp\n    port: 25\n    component: sample\n  - name: dup\n    protocol: udp\n    port: 26\n    component: sample",
        null,
        "ports[1].name 'dup' is declared twice",
    ],
    'hostPort in manifest' => [
        '',
        str_replace(
            'image: ${image:app}',
            "image: \${image:app}\n          ports:\n            - containerPort: 7882\n              hostPort: 7882",
            minimalValidManifest(),
        ),
        'sets hostPort on container',
    ],
]);

test('setup accepts idempotent REST and JMAP steps and parses normalized definitions', function (): void {
    $yaml = minimalValidAppYaml(['extra' => <<<'YAML'
secrets:
  - name: admin-password
    kind: password
  - name: api-token
    kind: hex
setup:
  - name: trust-reverse-proxy
    method: POST
    path: /jmap
    port: 8080
    auth:
      scheme: basic
      username: admin
      secret_key: admin-password
    body:
      methodCalls:
        - ["x:Http/set", { update: { singleton: { useXForwarded: true } } }, "c1"]
    skip_when:
      method: POST
      path: /jmap
      body:
        methodCalls:
          - ["x:Http/get", { ids: ["singleton"] }, "c0"]
      json_path: methodResponses.0.1.list.0.useXForwarded
      equals: true
  - name: register-domain
    method: post
    path: /api/domains
    auth:
      scheme: bearer
      secret_key: api-token
    body:
      domain: ${host}
    skip_when:
      method: GET
      path: /api/domains/${host}
      status: 200
YAML]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $spec = AppSpec::fromDirectory($dir);
    $steps = $spec->setupSteps();

    expect((new AppSchema)->validate($spec)->errors)->toBeEmpty()
        ->and($steps)->toHaveCount(2)
        ->and($steps[0]['auth'])->toBe([
            'scheme' => 'basic',
            'secret_key' => 'admin-password',
            'username' => 'admin',
            'header' => null,
        ])
        ->and($steps[1]['method'])->toBe('POST')
        ->and($steps[1]['skip_when']['status'])->toBe(200);
});

test('a setup step can say the app must restart to read what it set', function (): void {
    $step = fn (string $restart): string => <<<YAML
secrets:
  - name: admin-password
    kind: password
setup:
  - name: point-at-storage
    method: POST
    path: /settings
    auth:
      scheme: basic
      username: admin
      secret_key: admin-password
    {$restart}
    skip_when:
      method: GET
      path: /settings
      status: 204
YAML;
    $spec = fn (string $restart): AppSpec => AppSpec::fromDirectory(
        writeTempApp(minimalValidAppYaml(['extra' => $step($restart)]), ['manifests/shared.yaml' => minimalValidManifest()]),
    );

    expect((new AppSchema)->validate($spec('restart: true'))->errors)->toBeEmpty()
        ->and($spec('restart: true')->restartsAfterSetup())->toBeTrue()
        ->and($spec('restart: false')->restartsAfterSetup())->toBeFalse()
        ->and($spec('port: 8080')->restartsAfterSetup())->toBeFalse()
        ->and((new AppSchema)->validate($spec('restart: sometimes'))->errors)
        ->toContain('setup[0].restart must be true or false. Set it to true when the app reads what the step sets only when it starts.');
});

test('setup rejects invalid methods, non-relative paths, unknown secrets, missing skip_when, and unknown placeholders', function (string $setupYaml, string $error): void {
    $yaml = minimalValidAppYaml(['extra' => <<<YAML
secrets:
  - name: api-token
    kind: hex
setup:
{$setupYaml}
YAML]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $spec = AppSpec::fromDirectory($dir);
    $errors = (new AppSchema)->validate($spec)->errors;

    expect(implode("\n", $errors))->toContain($error);
})->with([
    'missing skip_when' => [
        "  - name: one\n    method: POST\n    path: /init",
        'skip_when is required',
    ],
    'external URL in path' => [
        "  - name: one\n    method: POST\n    path: https://evil.example.com/steal\n    skip_when:\n      method: GET\n      path: /ok\n      status: 200",
        "relative path starting with '/'",
    ],
    'unknown secret_key' => [
        "  - name: one\n    method: POST\n    path: /init\n    auth:\n      scheme: bearer\n      secret_key: nope\n    skip_when:\n      method: GET\n      path: /ok\n      status: 200",
        "secret_key 'nope' is not one of the app's secrets",
    ],
    'header scheme without header name' => [
        "  - name: one\n    method: POST\n    path: /init\n    auth:\n      scheme: header\n      secret_key: api-token\n    skip_when:\n      method: GET\n      path: /ok\n      status: 200",
        'auth.header is required',
    ],
    'skip_when without matcher' => [
        "  - name: one\n    method: POST\n    path: /init\n    skip_when:\n      method: GET\n      path: /ok",
        'must specify at least one matcher',
    ],
    'unknown placeholder in body' => [
        "  - name: one\n    method: POST\n    path: /init\n    body:\n      x: \${nope_bad}\n    skip_when:\n      method: GET\n      path: /ok\n      status: 200",
        "unknown placeholder '\${nope_bad}'",
    ],
]);

test('platform packages allow DaemonSet and read-only hostPath within declared prefixes while non-platform apps cannot', function (): void {
    $daemonSet = <<<'YAML'
apiVersion: apps/v1
kind: DaemonSet
metadata:
  name: promtail
  namespace: ${namespace}
spec:
  selector:
    matchLabels:
      app: promtail
  template:
    metadata:
      labels:
        app: promtail
    spec:
      containers:
        - name: promtail
          image: ${image:app}
          volumeMounts:
            - name: pods
              mountPath: /var/log/pods
              readOnly: true
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
      volumes:
        - name: pods
          hostPath:
            path: /var/log/pods
YAML;

    $platformDir = writeTempApp(minimalValidAppYaml([
        'extra' => <<<'YAML'
provides:
  monitoring: {}
exceptions:
  - kind: DaemonSet
    reason: Node log collector runs once per node
  - kind: hostPath
    paths: [/var/log/pods]
    reason: Reads container logs from node filesystem
YAML,
    ]), ['manifests/shared.yaml' => $daemonSet]);

    $platformSpec = AppSpec::fromDirectory($platformDir);
    expect($platformSpec->isPlatformPackage())->toBeTrue()
        ->and($platformSpec->declaredExceptions())->toHaveCount(2)
        ->and((new AppSchema)->validate($platformSpec)->errors)->toBeEmpty();

    $nonPlatformDir = writeTempApp(minimalValidAppYaml([
        'extra' => <<<'YAML'
exceptions:
  - kind: DaemonSet
    reason: Want daemonset on normal app
  - kind: hostPath
    paths: [/var/log/pods]
    reason: Want hostPath on normal app
YAML,
    ]), ['manifests/shared.yaml' => $daemonSet]);
    expect((new AppSchema)->validate(AppSpec::fromDirectory($nonPlatformDir))->errors)->not->toBeEmpty();

    $writableHostPath = str_replace('readOnly: true', 'readOnly: false', $daemonSet);
    $writableDir = writeTempApp(minimalValidAppYaml([
        'extra' => <<<'YAML'
provides:
  monitoring: {}
exceptions:
  - kind: DaemonSet
    reason: Node log collector
  - kind: hostPath
    paths: [/var/log/pods]
    reason: Reads container logs
YAML,
    ]), ['manifests/shared.yaml' => $writableHostPath]);
    expect(implode("\n", (new AppSchema)->validate(AppSpec::fromDirectory($writableDir))->errors))
        ->toContain('only read-only hostPath mounts are permitted');

    $unlistedPath = str_replace('path: /var/log/pods', 'path: /etc/shadow', $daemonSet);
    $unlistedDir = writeTempApp(minimalValidAppYaml([
        'extra' => <<<'YAML'
provides:
  monitoring: {}
exceptions:
  - kind: DaemonSet
    reason: Node log collector
  - kind: hostPath
    paths: [/var/log/pods]
    reason: Reads container logs
YAML,
    ]), ['manifests/shared.yaml' => $unlistedPath]);
    expect(implode("\n", (new AppSchema)->validate(AppSpec::fromDirectory($unlistedDir))->errors))
        ->toContain("hostPath '/etc/shadow' is not covered");
});

function headersMiddleware(string $name = '${name}-headers', string $spec = "  headers:\n    customRequestHeaders:\n      CF-Connecting-IP: \"\""): string
{
    return <<<YAML
---
apiVersion: traefik.io/v1alpha1
kind: Middleware
metadata:
  name: {$name}
  namespace: \${namespace}
spec:
{$spec}
YAML;
}

test('an app may ship a Traefik Middleware of an allowed type and add it to a host', function (): void {
    $yaml = minimalValidAppYaml(['extra' => "hosts:\n  - prefix: app\n    port: 80\n    middlewares: [\"\${name}-headers\"]\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()."\n".headersMiddleware()]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    expect($result->isValid())->toBeTrue(implode("\n", $result->errors))
        ->and(AppSpec::fromDirectory($dir)->hostMiddlewares(0))->toBe(['${name}-headers']);
});

test('a shipped Middleware must be one allowed type, use traefik.io/v1alpha1 and avoid LaraKube\'s names', function (string $middleware, string $error): void {
    $dir = writeTempApp(minimalValidAppYaml(), ['manifests/shared.yaml' => minimalValidManifest()."\n".$middleware]);

    expect(implode("\n", (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors))->toContain($error);
})->with([
    'forwardAuth' => [headersMiddleware(spec: "  forwardAuth:\n    address: http://evil.example/auth"), 'must set exactly one of'],
    'chain' => [headersMiddleware(spec: "  chain:\n    middlewares:\n      - name: sso-forwardauth\n        namespace: other"), 'must set exactly one of'],
    'errors' => [headersMiddleware(spec: "  errors:\n    status: [\"500\"]\n    service:\n      name: other\n      namespace: other\n      port: 80\n    query: /"), 'must set exactly one of'],
    'plugin' => [headersMiddleware(spec: "  plugin:\n    anything: {}"), 'must set exactly one of'],
    'two types' => [headersMiddleware(spec: "  compress: {}\n  retry:\n    attempts: 2"), 'must set exactly one of'],
    'no type' => [headersMiddleware(spec: '  {}'), 'must set exactly one of'],
    'old apiVersion' => [str_replace('traefik.io/v1alpha1', 'traefik.containo.us/v1alpha1', headersMiddleware()), 'must use apiVersion traefik.io/v1alpha1'],
    'SSO name' => [headersMiddleware(name: 'sso-forwardauth'), "name 'sso-forwardauth' is reserved"],
    'VPN-only name' => [headersMiddleware(name: 'sample-vpn-only-${instance}'), 'is reserved'],
    'other namespace' => [str_replace('${namespace}', 'kube-system', headersMiddleware()), "must be '\${namespace}'"],
]);

test('hosts.middlewares may only name Middlewares the app ships', function (string $middlewares, string $error): void {
    $yaml = minimalValidAppYaml(['extra' => "hosts:\n  - prefix: app\n    port: 80\n    middlewares: {$middlewares}\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()."\n".headersMiddleware()]);

    expect(implode("\n", (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors))->toContain($error);
})->with([
    'not shipped' => ['[missing-headers]', "names 'missing-headers', but no manifest ships"],
    'another namespace' => ['[kube-system-admin@kubernetescrd]', 'not references to other namespaces or providers'],
    'a file provider' => ['["admin@file"]', 'not references to other namespaces or providers'],
    'LaraKube SSO' => ['[sso-forwardauth]', "can't name 'sso-forwardauth'"],
    'LaraKube VPN-only' => ['["sample-vpn-only-${instance}"]', 'can\'t name'],
    'not a list' => ['headers', 'must be a list of Middleware names'],
]);

test('refuses a manifest that reads an env input as a placeholder', function (): void {
    $yaml = minimalValidAppYaml([
        'extra' => <<<'YAML'
inputs:
  - key: stripe_secret
    type: secret
    env: STRIPE_SECRET
  - key: workspace_title
    type: string
YAML,
    ]);

    $manifest = <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  template:
    spec:
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: TITLE
              value: ${input:workspace_title}
            - name: STRIPE
              value: ${input:stripe_secret}
YAML;

    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));
    $joined = implode("\n", $result->errors);

    expect($joined)->toContain("uses '\${input:stripe_secret}', but input 'stripe_secret' goes to env key STRIPE_SECRET")
        ->and($joined)->not->toContain('workspace_title');
});

test('the upstream version is shown when the package names one, its own version otherwise', function (): void {
    $withUpstream = AppSpec::fromDirectory(writeTempApp(minimalValidAppYaml(['extra' => 'app_version: 2.47.7']), ['manifests/shared.yaml' => minimalValidManifest()]));
    $without = AppSpec::fromDirectory(writeTempApp(minimalValidAppYaml(), ['manifests/shared.yaml' => minimalValidManifest()]));

    expect($withUpstream->version)->toBe('1.0.0')
        ->and($withUpstream->appVersion)->toBe('2.47.7')
        ->and($withUpstream->displayVersion())->toBe('2.47.7')
        ->and((new AppSchema)->validate($withUpstream)->isValid())->toBeTrue()
        ->and($without->appVersion)->toBeNull()
        ->and($without->displayVersion())->toBe('1.0.0');
});

test('an upstream version that is not a plain version string is refused', function (string $value): void {
    $spec = AppSpec::fromDirectory(writeTempApp(minimalValidAppYaml(['extra' => "app_version: {$value}"]), ['manifests/shared.yaml' => minimalValidManifest()]));

    expect((new AppSchema)->validate($spec)->errors)->toContain(
        "app_version '".((string) $spec->appVersion)."' must be the upstream app's version, like 2.47.7 (letters, digits, '.', '_', '+', '-').",
    );
})->with([
    'empty' => ['""'],
    'spaces' => ['"2.47 beta"'],
    'a list' => ['[1, 2]'],
]);

test('the credentials Secret keeps its usual name unless the package names another token', function (): void {
    $usual = AppSpec::fromDirectory(writeTempApp(minimalValidAppYaml(), ['manifests/shared.yaml' => minimalValidManifest()]));
    $named = AppSpec::fromDirectory(writeTempApp(minimalValidAppYaml(['extra' => 'credentials_token: secrets']), ['manifests/shared.yaml' => minimalValidManifest()]));

    expect($usual->credentialsSecretName('vault-example-com'))->toBe('sample-credentials-vault-example-com')
        ->and($named->credentialsSecretName('vault-example-com'))->toBe('sample-secrets-vault-example-com')
        ->and((new AppSchema)->validate($named)->isValid())->toBeTrue();
});

test('a credentials token that is malformed or taken by LaraKube is refused', function (string $token, string $error): void {
    $spec = AppSpec::fromDirectory(writeTempApp(minimalValidAppYaml(['extra' => "credentials_token: {$token}"]), ['manifests/shared.yaml' => minimalValidManifest()]));

    expect(implode("\n", (new AppSchema)->validate($spec)->errors))->toContain($error);
})->with([
    'uppercase' => ['Secrets', 'must be lowercase letters'],
    'taken' => ['custom', 'names a Secret LaraKube already makes'],
]);

/** A package that is either a whole VPN or only a gateway to one, as `mode` says. */
function twoModeApp(array $replace = []): AppSpec
{
    $yaml = str_replace("manifests:\n", <<<'YAML'
  - name: dashboard
    when: "inputs.mode == 'new'"
inputs:
  - key: mode
    type: select
    default: new
  - key: vpn_url
    required: true
    when: "inputs.mode == 'join'"
provides:
  vpn:
    when: "inputs.mode == 'new'"
wiring:
  oidc:
    redirect_path: /callback
    when: "inputs.mode == 'new'"
  vpn:
    middleware_name: sample-vpn-only-${instance}
backup:
  volumes:
    - component: sample
      claim: storage
      when: "inputs.mode == 'new'"
    - component: sample
      claim: identity
manifests:

YAML, minimalValidAppYaml());

    return AppSpec::fromDirectory(writeTempApp(strtr($yaml, $replace), ['manifests/shared.yaml' => minimalValidManifest()]));
}

test('forInputs leaves out the parts this install does not have', function (): void {
    $spec = twoModeApp();
    expect((new AppSchema)->validate($spec)->errors)->toBe([]);

    $new = $spec->forInputs($spec->defaultInputs());
    expect(array_column($new->components, 'name'))->toBe(['sample', 'dashboard'])
        ->and($new->provides('vpn'))->not->toBeNull()
        ->and($new->hasOidc())->toBeTrue()
        ->and(array_column($new->backup['volumes'], 'claim'))->toBe(['storage', 'identity']);

    $join = $spec->forInputs(['mode' => 'join']);
    expect(array_column($join->components, 'name'))->toBe(['sample'])
        ->and($join->provides('vpn'))->toBeNull()
        ->and($join->hasOidc())->toBeFalse()
        ->and(array_keys($join->wiring))->toBe(['vpn'])
        ->and(array_column($join->backup['volumes'], 'claim'))->toBe(['identity'])
        ->and($join->resourceStem('a-b'))->toBe($spec->resourceStem('a-b'))
        ->and($join->rawYaml)->toBe($spec->rawYaml);
});

test('forInputs changes nothing in a package without conditions', function (): void {
    $spec = AppSpec::fromYaml(minimalValidAppYaml(['extra' => "provides:\n  vpn: {}\nbackup:\n  volumes:\n    - claim: storage\n"]));

    expect($spec->forInputs(['mode' => 'join']))->toEqual($spec);
});

test('an input whose condition does not hold is not asked', function (): void {
    $input = twoModeApp()->inputs[1];

    expect(AppSpec::inputApplies($input, ['mode' => 'join']))->toBeTrue()
        ->and(AppSpec::inputApplies($input, ['mode' => 'new']))->toBeFalse()
        ->and(AppSpec::inputApplies($input, []))->toBeFalse()
        ->and(AppSpec::inputApplies(['key' => 'db'], []))->toBeTrue();
});

test('conditions on parts are checked', function (array $replace, string $error): void {
    expect(implode("\n", (new AppSchema)->validate(twoModeApp($replace))->errors))->toContain($error);
})->with([
    'the first component' => [["  - name: sample\n" => "  - name: sample\n    when: inputs.mode\n"], "components.sample names everything the app creates, so it can't have a when: condition."],
    'a broken condition' => [["  vpn:\n    when: \"inputs.mode == 'new'\"" => "  vpn:\n    when: \"mode is new\""], 'provides.vpn.when: Unsupported condition clause'],
    'not text' => [["claim: storage\n      when: \"inputs.mode == 'new'\"" => "claim: storage\n      when: true"], 'backup.volumes[0].when must be a condition.'],
    'something only known while installing' => [["redirect_path: /callback\n    when: \"inputs.mode == 'new'\"" => "redirect_path: /callback\n    when: \"requires.database.engine == 'mysql'\""], 'wiring.oidc.when can only read inputs.'],
]);
