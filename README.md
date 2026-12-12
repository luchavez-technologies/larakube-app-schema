# LaraKube app schema

The rules a LaraKube app package must follow: its `app.yaml` and the Kubernetes manifests beside it. The LaraKube CLI checks a package with these rules before it installs one, and LaraKube Cloud checks a release with the same rules before it publishes one, so a mistake is caught when it is saved, not on a customer's server.

## Installation

```bash
composer require larakube/app-schema
```

## Usage

```php
use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;

$spec = AppSpec::fromDirectory('/path/to/app'); // app.yaml plus manifests/*.yaml
$result = app(AppSchema::class)->validate($spec);

if (! $result->isValid()) {
    foreach ($result->errors as $error) {
        echo $error.PHP_EOL;
    }
}
```

`AppSpec::fromYaml($yaml, $directory)` takes the YAML as a string, for packages held in a database.

The package needs only PHP and `symfony/yaml`. Its Laravel service provider just registers `AppSchema` in the container, so the classes work outside Laravel too.

## Testing

```bash
composer test
```

## License

Functional Source License, Version 1.1, MIT Future License. See [LICENSE.md](LICENSE.md).
