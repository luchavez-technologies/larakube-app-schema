# Changelog

All notable changes to `app-schema` will be documented in this file.

## v0.11.0 - 2027-01-02

Parts of a package can depend on what the install answered. Components, backup volumes, `provides:` and `wiring:` entries may have a `when:` that reads the inputs, such as `when: "inputs.mode == 'new'"`. The first component can't, because it names everything the app creates.

`AppSpec::forInputs()` gives the package as one install has it, and `AppSpec::inputApplies()` says whether a question is asked at all.

## v0.10.0 - 2026-12-30

An app can have several databases that share its one login: `requires.database.extra: [auth]`, read in manifests as `${requires.database.extra.auth}`. Postgres only.

An app whose people sign in on one of its subdomains says which: `wiring.oidc.host: auth`. `AppSpec::oidcHost()` gives the address.

## v0.9.6 - 2026-12-30

A setup step can say `restart: true` when the app reads what it sets only at start.

## v0.9.5 - 2026-12-30

An app can say its files need a public address: `requires.s3.public_url: required`, for apps whose files people's browsers load straight from the storage.

## v0.9.4 - 2026-12-26

Describes Astro and Vite sites for the store: plain files, with their public values as build settings.

## v0.9.3 - 2026-12-26

Store env keys for NestJS apps and Docusaurus sites.

## v0.9.2 - 2026-12-25

Store env rules name the database and Redis keys a Laravel PHP package sets.

## v0.9.1 - 2026-12-25

Store env rules now cover Laravel PHP apps (`laravel`), the same as Laravel Go and Laravel Rust.

## v0.9.0 - 2026-12-22

A package can name the token of its credentials Secret with `credentials_token` (default `credentials`), so an install made before the package keeps its Secret. `AppSpec::credentialsSecretName()` gives the name.

## v0.8.0 - 2026-12-22

- A package can name the version of the app it runs as `app_version`, shown to people via `AppSpec::displayVersion()`. `version` stays the package's own release number, bumped on every change, packaging-only ones included.

## v0.7.0 - 2026-12-18

- Add `EnvSecrets`: the secret name patterns and value checks, shared by the LaraKube CLI's env key classifier.
- Add `StoreEnv`: the env keys a store package sets for each framework, database engine, Redis and storage, each framework's forced and suggested values, and `StoreEnv::plan()` for a version's `.env.example`. LaraKube Cloud uses it to draw the store form.

## v0.6.1 - 2026-12-18

- Refuse a manifest that reads an input with `env` as `${input:<key>}`: those inputs are stored in the app's custom env and never saved with its inputs, so the placeholder would render empty on a reinstall.
