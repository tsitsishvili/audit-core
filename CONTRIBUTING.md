# Contributing

This package is shared by internal Laravel applications. Keep changes small, explicit, and backward-compatible unless a major version is planned.

Before contributing, read the [Coding Standards](CODING_STANDARDS.md).

## About this repository

`tsitsishvili/audit-core` is the core of Elastic Audit: the logging API, redaction, queued writes, dashboards, the
MCP server and the contracts a storage driver implements. It stores nothing itself. The drivers are separate
repositories:

- [`tsitsishvili/elastic-audit`](https://github.com/tsitsishvili/elastic-audit) stores logs in Elasticsearch and holds
  performance monitoring.
- [`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database) stores logs in MySQL, MariaDB,
  PostgreSQL or SQLite.
- [`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file) stores logs in daily JSON Lines files.

Every driver requires `tsitsishvili/audit-core`. A change a driver needs, such as a new contract method or a shared
data object, lands here first and is tagged before the driver raises its `tsitsishvili/audit-core` constraint.

- Every class keeps the `Tsitsishvili\ElasticAudit\` namespace, whichever package holds it. Core must not use a class
  from a driver, nor require `elasticsearch/elasticsearch`.
- The tests here run against in-memory stores, so they need no Elasticsearch or database server. Tests of a driver's
  own behavior belong in that driver's repository.
- `Tsitsishvili\ElasticAudit\Testing\` (`src/Testing`) is the test kit the drivers use: a Testbench `TestCase`
  that registers the core provider and the driver's providers, in-memory stores, a `LogDataFactory`, fixtures, and the
  `HttpLogStoreContractTest` and `ActivityLogStoreContractTest` suites every driver extends to prove it honors the
  store contracts. Keep it stable like public API, and update the contract suites when a contract changes.
- `AGENTS.md` and `resources/boost` ship with this package; Laravel Boost finds them in `tsitsishvili/audit-core`.
  Link files outside this repository with absolute GitHub URLs, because `AGENTS.md` is read from `vendor/`.

## Local Setup

Composer lock files are intentionally not committed for this library. Confirm the active PHP binary first, then resolve
dependencies for that runtime:

```bash
php -v
composer update
npm ci
```

If multiple PHP versions are installed, invoke Composer through the intended binary. For example, a Homebrew PHP 8.4
installation may use:

```bash
/opt/homebrew/opt/php@8.4/bin/php /usr/local/bin/composer update
```

Do not reuse a `vendor/` directory resolved by a newer PHP version when testing an older runtime. Either resolve
dependencies again with that runtime or use a clean container.

Validate Composer metadata and run the checks:

```bash
composer validate --no-check-publish
composer audit --no-dev
composer analyse
composer format:test
composer test
```

To try a change against a driver, add a gitignored `composer.local.json` in the driver's checkout with a `path`
repository for `../audit-core`, and run `COMPOSER=composer.local.json composer update` there. Never commit a `path`
repository. Give it the version the drivers require, because a checkout on a topic branch reads as `dev-<branch>` and
fails `^1.2`:

```json
"repositories": [{"type": "path", "url": "../audit-core", "options": {"symlink": true, "versions": {"tsitsishvili/audit-core": "1.2.x-dev"}}}]
```

Generated files under `public/vendor/elastic-audit` are committed so Composer consumers do not need Node.js; rebuild
them with `npm run build` and commit them whenever dashboard templates, CSS, JavaScript, or frontend dependencies
change. The Performance dashboard's views live in `resources/views/metrics` and use these same assets; they are covered by
`@source '../views'`, so check that new views stay under `resources/views`.

## Development Guidelines

- Preserve the public API unless the change is released as a new major version.
- Keep logging failures isolated from application/provider behavior.
- Never store raw secrets, tokens, passwords, full payment data, or unredacted authorization headers.
- Do not resolve trusted log metadata from user-controlled request input.
- Keep config keys backward-compatible when possible.
- Add or update tests when changing logging behavior, redaction behavior, queue behavior, commands, or storage contracts.
- Update [`README.md`](README.md) and the guide that covers the change ([`AUDIT_LOGS.md`](AUDIT_LOGS.md),
  [`ACTIVITY_LOGS.md`](ACTIVITY_LOGS.md), [`MCP.md`](MCP.md) or [`METRICS.md`](METRICS.md)) when installation,
  configuration, or usage changes. Keep [`AGENTS.md`](AGENTS.md) and `resources/boost` in step with them.
- A fact about one driver's storage belongs in that driver's README. The guides here summarize it and link there.
- Update [`CHANGELOG.md`](CHANGELOG.md) for every notable change.
- Security reports follow the [Security Policy](SECURITY.md).

## Versioning

Use Git tags as Composer versions.

```bash
git tag v1.0.0
git push origin v1.0.0
```

Version rules:

- `PATCH`, for example `v1.0.1`: bug fixes only.
- `MINOR`, for example `v1.1.0`: backward-compatible features.
- `MAJOR`, for example `v2.0.0`: breaking changes.

Breaking changes include:

- Removing or renaming public classes, methods, config keys, commands, or contracts.
- Changing enum contract expectations.
- Changing indexed document shape in a way that breaks existing dashboards or queries.
- Changing queue behavior in a way consuming applications must adapt to.
- Changing redaction behavior in a way that affects security assumptions.

### Branch Policy

- `main` is the source of the latest stable release and must remain releasable.
- Use short-lived topic branches for features and fixes.
- Keep `vN.x` branches only when an older major is receiving intentional backports.
- Do not use a permanent `dev` branch as an integration branch; it obscures which line is releasable.
- Tag releases from `main`. Backport tags may be created from the corresponding supported maintenance branch.

## Release Checklist

Before tagging a release:

- Confirm the package installs in a consuming Laravel application.
- Run Composer validation.
- Run the runtime dependency audit.
- Run tests.
- Run static analysis and the formatting check.
- Run the PHP compatibility matrix and confirm the drivers' own test suites pass against the new core.
- Rebuild dashboard assets.
- Review redaction-sensitive changes carefully.
- Update `CHANGELOG.md`.
- Commit the release changes.
- Tag the release with a SemVer tag, for example `v1.0.0`.
- Push the tag to GitHub.

## Pull Request Checklist

Before requesting review:

- The change is scoped to one behavior or feature.
- Tests were added or updated when behavior changed.
- Documentation was updated when usage changed.
- `CHANGELOG.md` includes the change under `[Unreleased]`.
- No generated dependencies, IDE files, local env files, or logs are included.
- No secrets or real provider payloads are included in code, tests, or docs.
