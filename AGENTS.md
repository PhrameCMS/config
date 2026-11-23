# AGENTS.md — `phramecms/config`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://git.itsup.dk/PhrameCMS/cms/src/branch/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/config` provides Drupal-inspired Configuration Management (CMI) built for GitOps and safe AI-agent configuration mutations:
- Pluggable `ConfigStorageInterface` (`DatabaseConfigStorage`, `FileConfigStorage`, `InMemoryConfigStorage`)
- Deterministic canonical JSON/YAML export & import
- JSON Schema validation via `phrame.config_schema` tagged services
- Dry-run diff preview, atomic transactional apply, immutable snapshots, and rollback
- Core Operations: `config.list`, `config.get`, `config.set`, `config.delete`, `config.diff`, `config.export`, `config.import`, `config.snapshots`, `config.rollback`

## Strict Boundaries (Non-Goals)
- No editorial content storage (`phramecms/entity`)
- No secret/credential storage (never persist API tokens or DB passwords in exported config)
- No HTTP routing or MCP transport code (`phramecms/api`, `phramecms/mcp`)

## Dependencies (Early `0.x` Forgejo VCS)
- `phramecms/core` via `https://git.itsup.dk/PhrameCMS/core.git`
- `phramecms/database` (optional adapter) via `https://git.itsup.dk/PhrameCMS/database.git`

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Config\` -> `src/`, tests: `PhrameCms\Config\Tests\` -> `tests/`.
- Exports MUST be byte-for-byte deterministic (sorted keys, consistent formatting) so diffs stay clean.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
