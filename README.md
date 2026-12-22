# Elastic Audit core

`tsitsishvili/audit-core` is the core of Elastic Audit: HTTP and
activity audit logging for Laravel with redaction, queued writes, dashboards and an optional MCP server. It does not
store anything itself. Records go to a storage driver, so install one next to it:

- [`tsitsishvili/elastic-audit`](https://github.com/tsitsishvili/elastic-audit) for Elasticsearch
- [`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database) for MySQL, MariaDB, PostgreSQL or SQLite
- [`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file) for daily JSON Lines files on one server

## Install

```bash
composer require tsitsishvili/audit-database
# or: composer require tsitsishvili/elastic-audit
# or: composer require tsitsishvili/audit-file
```

Each driver requires `tsitsishvili/audit-core`, so requiring the driver installs the core.

## Configuration

Publish the config files you need:

```bash
php artisan vendor:publish --tag=elastic-audit-http       # config/http_logs.php and the enum stubs
php artisan vendor:publish --tag=elastic-audit-activity   # config/activity_logs.php
php artisan vendor:publish --tag=elastic-audit-mcp        # config/elastic_audit_mcp.php
```

| Env variable | Config key | Default |
|---|---|---|
| `HTTP_LOGS_ENABLED` | `http_logs.enabled` | `false` |
| `HTTP_LOGS_DRIVER` | `http_logs.driver` | `elasticsearch` |
| `HTTP_LOGS_QUEUE` | `http_logs.queue` | `default` |
| `HTTP_LOGS_RETENTION_DAYS` | `http_logs.retention_days` | `360` |
| `HTTP_LOGS_SAMPLE_RATE` | `http_logs.sample_rate` | `1.0` |
| `HTTP_LOGS_DASHBOARD_ENABLED` | `http_logs.dashboard.enabled` | `true` |
| `ACTIVITY_LOGS_ENABLED` | `activity_logs.enabled` | `true` |
| `ACTIVITY_LOGS_DRIVER` | `activity_logs.driver` | `elasticsearch` |
| `ACTIVITY_LOGS_QUEUE` | `activity_logs.queue` | `default` |
| `ACTIVITY_LOGS_RETENTION_DAYS` | `activity_logs.retention_days` | `360` |
| `ACTIVITY_LOGS_DASHBOARD_ENABLED` | `activity_logs.dashboard.enabled` | `true` |
| `ELASTIC_AUDIT_DASHBOARD_PREFIX` | `*.dashboard.prefix` | `logger` |
| `ELASTIC_AUDIT_MCP_ENABLED` | `elastic_audit_mcp.enabled` | `false` |

The driver is one of `elasticsearch`, `database` or `file`, chosen per subsystem. It is set in `.env`, so environments
can differ (log files locally and Elasticsearch in production, for example), as long as the package of the driver an
environment names is installed there. The config files hold more keys (job retries, body limits, redaction); see them
for the full list.

## Installer

After requiring a driver, run the installer:

```bash
php artisan elastic-audit:install
```

The installer shows a checklist of features (activity logs, HTTP logs, metrics, profiles, MCP), pre-ticked with what is
already on. Metrics and profiles are offered only when the Elasticsearch driver (`tsitsishvili/elastic-audit`) is
installed. Skip the checklist with `--all` or `--activity`, `--http`, `--metrics`, `--profiles`, `--mcp`; a
non-interactive run needs one of them. When more than one driver is installed, it asks where HTTP logs and where
activity logs should be stored. `--http-driver=` and `--activity-driver=` (`elasticsearch`, `database` or `file`)
answer without asking, and a non-interactive re-run keeps the driver the application already uses.

It publishes the config files and enum stubs and writes `.env` and `.env.example`, including `HTTP_LOGS_DRIVER` and
`ACTIVITY_LOGS_DRIVER`. Then each driver in use sets up its storage:

- **Elasticsearch:** unless you pass `--no-elasticsearch`, it creates the lifecycle policy and the missing indexes. It
  never rolls an existing index over.
- **Database:** it publishes `config/audit_database.php` and the migrations, and asks before running
  `php artisan migrate`. A non-interactive run lists the command instead. It does not set `AUDIT_DB_CONNECTION` or
  schedule pruning; see the [`audit-database` README](https://github.com/tsitsishvili/audit-database#readme).
- **Log files:** it publishes `config/audit_file.php` and creates the log directories. It does not schedule pruning;
  see the [`audit-file` README](https://github.com/tsitsishvili/audit-file#readme).

It never overwrites an existing config file, and a re-run never publishes a migration twice. Running it again adds
features, and unticking one switches it off (config, indexes, tables and data are kept). It ends with what is left to
do: storage commands it did not run, the queue worker, dashboard and MCP authorisation.

## AI agents

Elastic Audit ships package-owned agent resources that teach coding agents how to configure the package, choose a
storage driver, use its HTTP and activity APIs, preserve trusted audit metadata, apply redaction, and verify queued
logging without a live Elasticsearch cluster or database. They work with or without
[Laravel Boost](https://laravel.com/docs/boost).

| Resource                                           | Purpose                                           |
| -------------------------------------------------- | ------------------------------------------------- |
| `resources/boost/guidelines/core.blade.php`        | Always-on rules, injected by Boost                |
| `resources/boost/skills/elastic-audit-development` | Agent Skill loaded on demand for integration work |
| `AGENTS.md`                                        | Standalone guide for agents, no tooling required  |

### With Laravel Boost

Boost is optional and is not a runtime dependency. In a consuming Laravel application, install it normally:

```bash
composer require laravel/boost --dev
php artisan boost:install
```

Boost discovers the package's guidelines and skill automatically and writes them to the application's configured
coding-agent files. If Boost was installed before Elastic Audit, pick up the newly available resources with:

```bash
php artisan boost:update --discover
```

Select `tsitsishvili/audit-core (guidelines, skills)` when prompted.

> Discovery requires `tsitsishvili/audit-core` to be a direct entry in the application's `composer.json`. Boost does
> not scan transitive dependencies, so an application that requires only a driver (`tsitsishvili/elastic-audit`,
> `tsitsishvili/audit-database` or `tsitsishvili/audit-file`) also needs `composer require tsitsishvili/audit-core`.

### Without Laravel Boost

Every agent resource is plain Markdown, so no tooling is required. Either point the agent at the guide in place:

```
vendor/tsitsishvili/audit-core/AGENTS.md
```

...or copy the resources into the application so they sit alongside its own agent configuration:

```bash
php artisan vendor:publish --tag=elastic-audit-ai
```

This publishes:

- `.ai/skills/elastic-audit-development/`: the Agent Skill, ready to move to `.claude/skills/`, `.cursor/skills/`,
  `.github/skills/`, or wherever the application's agent reads skills from.
- `AGENTS.elastic-audit.md`: the standalone guide, to reference from or paste into the application's root `AGENTS.md`
  or `CLAUDE.md`.

Published files are copies. Re-run the command with `--force` after upgrading the package to refresh them.

> If the application later adopts Laravel Boost, Boost treats `.ai/skills/elastic-audit-development` as a user-owned
> skill and prefers it over the package's own copy. Either keep the published copy refreshed with `--force`, or delete
> it and let Boost read the skill straight from the package.

## More

- [Installer](#installer) and [AI agents](#ai-agents)
- [Audit Logs](AUDIT_LOGS.md) and [Activity Logs](ACTIVITY_LOGS.md): the guides for HTTP and activity logs
- [MCP](MCP.md): the read-only MCP server
- [Metrics](METRICS.md): application performance monitoring, the Performance dashboard and profiles
- [Contributing](CONTRIBUTING.md) and [Security](SECURITY.md)
- [Elastic Audit](https://github.com/tsitsishvili/elastic-audit#readme): the Elasticsearch driver, its metrics store
  and the upgrade notes

## License

MIT.
