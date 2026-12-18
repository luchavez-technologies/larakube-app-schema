# Changelog

All notable changes to `app-schema` will be documented in this file.

## v0.6.1 - 2026-12-18

- Refuse a manifest that reads an input with `env` as `${input:<key>}`: those inputs are stored in the app's custom env and never saved with its inputs, so the placeholder would render empty on a reinstall.
