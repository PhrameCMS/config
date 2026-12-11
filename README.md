<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Config (`phramecms/config`)

Drupal-inspired Configuration Management (CMI) module for **PhrameCMS**, built for deterministic GitOps and safe AI-agent configuration mutations.

## Installation

```bash
composer require phramecms/config
```

## Responsibilities

- **Active Config Store**: Pluggable backend (`DatabaseConfigStorage` via `phramecms/database`, `FileConfigStorage`, or `InMemoryConfigStorage`) for storing named configuration objects (e.g., `entity.type.content`, `entity.bundle.content.article`, `field.storage.content.field_summary`).
- **Deterministic Export & Import**: Export active configuration to canonical, sorted JSON sync files (`.json`) and import from configured sync storage with stable diffs.
- **JSON Schema Validation**: Every configuration namespace registers a JSON Schema via service tags (`phrame.config_schema`); invalid config is rejected before persisting.
- **Dry-Run & Diff Preview**: Inspect exact additions, modifications, and deletions before mutating active configuration.
- **Atomic Apply with Snapshots & Rollback**: Every mutation creates an immutable snapshot ID so human operators or AI agents can roll back cleanly (`config.rollback`).
- **Registered Operations**: `config.list`, `config.get`, `config.set`, `config.delete`, `config.diff`, `config.export`, `config.import`, `config.snapshots`, `config.rollback`.

## AI-First Design Role

Configuration defines the structure of a PhrameCMS site (entity types, bundles, fields, roles, API exposure). By enforcing JSON Schema validation, `dry_run` diffs, and automatic snapshots, AI agents can safely evolve site architecture without risking unrecoverable state corruption.

## Explicitly Out of Scope

- Storing editorial content records (see [`phramecms/entity`](https://github.com/PhrameCMS/entity))
- Secret/credential storage (secrets belong in environment variables or dedicated secret providers)

## Dependencies

- PHP `^8.5`
- `phramecms/core` (`^0.2`)
- `phramecms/database` (`^0.2`, optional when using filesystem or in-memory storage)

## Local Verification

```bash
composer check
```

Runs PHP syntax linting, PHPStan (`max`), PHP-CS-Fixer (`--dry-run`), and the PHPUnit test suite.

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution and architecture docs.
