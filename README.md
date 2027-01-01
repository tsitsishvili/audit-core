# Elastic Audit core

[![Tests](https://github.com/tsitsishvili/audit-core/actions/workflows/tests.yml/badge.svg)](https://github.com/tsitsishvili/audit-core/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/tsitsishvili/audit-core)](https://packagist.org/packages/tsitsishvili/audit-core)
[![License](https://img.shields.io/packagist/l/tsitsishvili/audit-core)](LICENSE)

`tsitsishvili/audit-core` is the core of Elastic Audit: HTTP and
activity audit logging for Laravel with redaction, queued writes, dashboards and an optional MCP server. It does not
store anything itself. Records go to a storage driver, a package installed next to it:

| Driver | Package | Stores logs in | Setup guide |
|---|---|---|---|
| `elasticsearch` | [`tsitsishvili/elastic-audit`](https://github.com/tsitsishvili/elastic-audit#readme) | Elasticsearch 8 or 9 | [Create Elasticsearch Index](AUDIT_LOGS.md#create-elasticsearch-index) |
| `database` | [`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database#readme) | MySQL, MariaDB, PostgreSQL or SQLite | [Database Storage](AUDIT_LOGS.md#database-storage) |
| `file` | [`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file#readme) | Daily JSON Lines files on one server | [File Storage](AUDIT_LOGS.md#file-storage) |

Each driver can also store the data of [performance monitoring](METRICS.md#where-performance-data-is-stored):
`audit-database` from 1.4.0 and `audit-file` from 1.3.0.

The guides are listed under [Documentation](#documentation).

## Install

```bash
composer require tsitsishvili/audit-core
php artisan elastic-audit:install
```

The [installer](#installer) asks which features to set up and which storage to use, then runs `composer require` for
what is missing.

You can also require a driver by hand:

```bash
composer require tsitsishvili/audit-database
# or: composer require tsitsishvili/elastic-audit
# or: composer require tsitsishvili/audit-file
```

Each driver requires `tsitsishvili/audit-core`, so requiring the driver installs the core. Requirements, the manual
steps and the full configuration reference are in the [Audit Logs guide](AUDIT_LOGS.md#requirements).

## Configuration

Publish the config files you need:

```bash
php artisan vendor:publish --tag=elastic-audit-http       # config/http_logs.php and the enum stubs
php artisan vendor:publish --tag=elastic-audit-activity   # config/activity_logs.php
php artisan vendor:publish --tag=elastic-audit-mcp        # config/elastic_audit_mcp.php
php artisan vendor:publish --tag=elastic-audit-config     # config/elastic_audit.php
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
| `ELASTIC_AUDIT_METRICS_ENABLED` | `elastic_audit_metrics.enabled` | `false` |
| `ELASTIC_AUDIT_METRICS_DRIVER` | `elastic_audit_metrics.driver` | [where the logs go](METRICS.md#the-default) |
| `ELASTIC_AUDIT_DASHBOARD_PREFIX` | `*.dashboard.prefix` | `logger` |
| `ELASTIC_AUDIT_SOURCE_APP` | `elastic_audit.source_app` | none |
| `ELASTIC_AUDIT_MCP_ENABLED` | `elastic_audit_mcp.enabled` | `false` |

The driver is one of `elasticsearch`, `database` or `file`, chosen per subsystem. It is set in `.env`, so environments
can differ (log files locally and Elasticsearch in production, for example), as long as the package of the driver an
environment names is installed there.

Set `ELASTIC_AUDIT_SOURCE_APP` per deployment, so that HTTP and activity entries name the application that wrote them
([Event Source](AUDIT_LOGS.md#event-source)). A command that cron invokes declares its runtime with
`SourceContext::useRuntime()`; otherwise its entries read `cli`.

The config files hold more keys (job retries, body limits, redaction); the
[configuration reference](AUDIT_LOGS.md#configuration-reference) and the
[activity configuration](ACTIVITY_LOGS.md#activity-configuration) list them, the
[MCP guide](MCP.md#configuration-reference) lists the MCP server's, and each driver's README lists its own.

## Installer

With the core installed, with or without a driver, run the installer:

```bash
php artisan elastic-audit:install
```

It shows a checklist of features (activity logs, HTTP logs, Performance, PHP profiles, MCP server), pre-ticked with
what is already on. Skip the checklist with `--all` or `--activity`, `--http`, `--metrics`, `--profiles`, `--mcp`; a
non-interactive run needs one of them.

When activity or HTTP logs are chosen without a driver option and a first-party storage is not installed, an interactive
run asks which storage to install. The list holds all three, with the installed ones ticked. Tick more than one to use
different storage in different environments. Unticking an installed storage does not remove it. When more than one
storage is installed or ticked, it then asks where HTTP logs and where activity logs should be stored. A log subsystem
that uses a store registered by the application itself is left alone, unless its driver option moves it.

Performance can go to any storage, and PHP profiles follow it. The storage is `--metrics-driver=` when given. Otherwise
the choices are the installed storages that can hold performance data, plus any storage fetched in this run. With one
choice it is used. With more, an interactive run asks "Where should performance data be stored?", and a non-interactive
run takes the default: `ELASTIC_AUDIT_METRICS_DRIVER` when it is set, else the storage of the activity logs, then of the
HTTP logs (for each, the storage chosen for it in this run, else the one it uses now), else the
[driver in use](METRICS.md#the-default).

An installed storage that is too old to hold performance data is not offered. It is used, and updated, only when nothing
else can hold the data or when `--metrics-driver` names it. With no storage at all, an interactive run asks which storage
to install. A non-interactive run fetches the one `ELASTIC_AUDIT_METRICS_DRIVER` names, else the database or file driver
a log is configured for, else `tsitsishvili/elastic-audit`. A metrics store registered by the application itself is left
alone, unless `--metrics-driver` moves the data.

These options answer without asking:

| Option | What it does |
|---|---|
| `--http-driver=`, `--activity-driver=` | `elasticsearch`, `database` or `file` for a log set up in this run, fetched if missing |
| `--metrics-driver=` | `elasticsearch`, `database` or `file` for performance data and PHP profiles, fetched if missing |
| `--storage=` | Installs a storage without making it the default for any log; repeat it for more than one |
| `--composer=` | Absolute path to the Composer binary to use instead of `composer` from the `PATH` |

A storage given with `--storage=` is never made a log's default. A log uses it only when `--http-driver=` or
`--activity-driver=` names it, or when you pick it when asked, and you are asked only when more than one storage is
available. The exception is the driver a log is already configured for, which is used once it is installed. That is
`elasticsearch` unless the application set another, so `--http --storage=elasticsearch` on a new application does put
HTTP logs on Elasticsearch. Performance takes such a storage by default only when it is installed and in use already,
when a log uses it, or when there is no other.
A log feature left without a storage is listed under "What's left".

A non-interactive run without a driver option keeps the driver the application already uses, when it is installed. It
does not pick a missing storage for the logs, so on the core alone name one:

```bash
php artisan elastic-audit:install --http --activity --http-driver=file --activity-driver=file --no-interaction
```

### What it fetches

| Needed for | `composer require` |
|---|---|
| A storage picked, given with `--storage=`, or named for a chosen log | `tsitsishvili/elastic-audit`, `audit-database` or `audit-file` |
| Performance or PHP profiles, when the chosen storage is missing or too old to hold them | that storage's package |
| MCP server without a usable `laravel/mcp` | `laravel/mcp:^1.3` |

`--all` adds no package of its own. It sets up Performance and PHP profiles only when an installed storage can hold
them or `--metrics-driver` names one. It switches the MCP server on even without a usable `laravel/mcp`, which is then
listed under "What's left". A driver option still fetches its storage, and when that brings a storage that can hold
performance data, `--all` sets up Performance and PHP profiles too. A storage named with `--storage=` does not count: add
`--metrics` to set up Performance anyway, or `--profiles` for both.

If a fetched package still cannot hold performance data, the run fails and names the package to update.

Composer is run as `composer require`, without `--with-all-dependencies`. If it fails, the installer publishes and
writes nothing, and prints the command to run by hand. If it succeeds, the setup finishes in a second PHP process,
which sees the new packages. Without a terminal (CI, Windows, `--no-interaction`) that process runs unattended.

### What it sets up

It publishes the config files and enum stubs and writes `.env` and `.env.example`, including `HTTP_LOGS_DRIVER`,
`ACTIVITY_LOGS_DRIVER` and `ELASTIC_AUDIT_METRICS_DRIVER`. The last one keeps performance data in place when the logs'
storage changes later. Then each driver in use sets up its storage:

- **Elasticsearch:** unless you pass `--no-elasticsearch`, it creates the lifecycle policy and the missing indexes. It
  never rolls an existing index over.
- **Database:** it publishes `config/audit_database.php` and the migrations, and asks before running
  `php artisan migrate`. A non-interactive run lists the command instead. It does not set `AUDIT_DB_CONNECTION` or
  schedule pruning; see the [`audit-database` README](https://github.com/tsitsishvili/audit-database#readme).
- **Log files:** it publishes `config/audit_file.php` and creates the log directories. It does not schedule pruning;
  see the [`audit-file` README](https://github.com/tsitsishvili/audit-file#readme).

It never overwrites an existing config file, and a re-run never publishes a migration twice. Running it again adds
features, and unticking one switches it off (config, indexes, tables and data are kept). It ends with what is left to
do: storage commands it did not run, log subsystems that are on but have nothing to store them, storage you ticked or
named with `--storage=` that this environment does not use, the queue worker, dashboard and MCP authorisation.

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

## Documentation

Guides in this repository:

- [Audit Logs](AUDIT_LOGS.md): third-party HTTP logs. Installation, the configuration reference, enums, outgoing
  requests and incoming callbacks, queues, the dashboard, pruning, redaction, sampling and troubleshooting. It also
  holds the storage guides: [Elasticsearch](AUDIT_LOGS.md#create-elasticsearch-index),
  [database](AUDIT_LOGS.md#database-storage) and [files](AUDIT_LOGS.md#file-storage).
- [Activity Logs](ACTIVITY_LOGS.md): manual logging, the `ActivityLoggable` trait, the document shape and the activity
  dashboard.
- [MCP](MCP.md): the optional read-only MCP server for AI assistants.
- [Metrics](METRICS.md): application performance monitoring, the Performance dashboard, traces and profiles.
- [Agent Guide](AGENTS.md): the rules and examples for AI coding agents; see [AI agents](#ai-agents).
- [Installer](#installer): the options of `php artisan elastic-audit:install`.

The storage drivers, each in its own repository:

- [elastic-audit](https://github.com/tsitsishvili/elastic-audit#readme): the Elasticsearch connection, the index and
  lifecycle commands, the health checks and the
  [metrics store](https://github.com/tsitsishvili/elastic-audit#performance-monitoring-storage). It also holds the
  [Upgrade Guide](https://github.com/tsitsishvili/elastic-audit/blob/main/UPGRADE.md), with the upgrade steps for each
  release that needs them.
- [audit-database](https://github.com/tsitsishvili/audit-database#readme): the connection, the tables and the
  migrations.
- [audit-file](https://github.com/tsitsishvili/audit-file#readme): the files, their permissions and the driver's
  [limits](https://github.com/tsitsishvili/audit-file#limits).

Project documents:

- [Changelog](CHANGELOG.md)
- [Security Policy and Threat Model](SECURITY.md)
- [Contributing](https://github.com/tsitsishvili/audit-core/blob/main/CONTRIBUTING.md)
- [Coding Standards](https://github.com/tsitsishvili/audit-core/blob/main/CODING_STANDARDS.md)

## Versioning

Releases follow [Semantic Versioning](https://semver.org) and are published as Git tags. `tsitsishvili/audit-core`,
`tsitsishvili/audit-database` and `tsitsishvili/audit-file` are on their own 1.x lines; `tsitsishvili/elastic-audit` is
on 7.x. Each driver's `composer.json` names the core versions it works with, so Composer keeps the set compatible.

## License

MIT.
