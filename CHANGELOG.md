# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Performance data (transactions, spans and PHP profiles) can be stored by any storage driver that registers a metrics
  store and a profile store. The database and file drivers do from `tsitsishvili/audit-database` 1.4.0 and
  `tsitsishvili/audit-file` 1.3.0. See [Where performance data is stored](METRICS.md#where-performance-data-is-stored).
- `elastic-audit:install --metrics-driver=` and the question "Where should performance data be stored?". PHP profiles
  follow Performance. The installer asks only among storages that can hold the data now or are fetched in the same run.
  The default follows the activity logs, then the HTTP logs: the storage chosen for the log in that run, else the one it
  uses now. The choice is written to `.env` as `ELASTIC_AUDIT_METRICS_DRIVER`.
- `Storage\FunctionComparison`, the window-over-window function comparison that a metrics store can share: `rows()`
  takes a callback that aggregates one window, and `trendInterval()` picks hourly or daily buckets, daily for an
  open-ended window. `rows()` gives the first call the caller's filters unchanged and reads trends from that call only,
  passes function names as strings, never asks for an empty list of names, and reads `from` and `to` in the filters'
  `timezone`.
- `elastic-audit:health` checks the queue, job options and retention of metrics and profiles for every metrics driver
  except `elasticsearch`, whose own health check does it.
- `elastic-audit:health` says which storage performance data goes to, and why, when `ELASTIC_AUDIT_METRICS_DRIVER` is not
  set and more than one installed storage can hold the data.
- Test kit: `MetricsStoreContractTest` also covers filters, transaction sorts, the trace limit, `functions()`,
  `functionStatistics()` with each of its sorts, its statuses and a function outside the top of one window, the slowest
  names, percentiles of equal durations and an empty window. A driver that extends it must pass the new cases.
  `InMemoryMetricsStore` has `$functionStatistics`, which `functionStatistics()` returns, and `$failure`, which every
  read throws while set.

### Changed

- `elastic_audit_metrics.driver` (`ELASTIC_AUDIT_METRICS_DRIVER`) no longer defaults to `elasticsearch`. Unset,
  performance data goes [where the logs go](METRICS.md#the-default): the activity logs' storage comes first, then the
  HTTP logs'. A published `config/elastic_audit_metrics.php` keeps `elasticsearch` only if it contains
  `'driver' => env('ELASTIC_AUDIT_METRICS_DRIVER', 'elasticsearch')`, as files published by core 1.1 to 1.4 do. A file
  published by `tsitsishvili/elastic-audit` up to 6.x has no `driver` key, so it follows the logs.
- **Upgrading with activity logs in a database or files and performance data in Elasticsearch:** this concerns an
  application with `tsitsishvili/elastic-audit` installed and `ACTIVITY_LOGS_DRIVER` set to `database` or `file`. Its
  performance data moves to the activity logs' storage when you update that driver to the version that stores
  performance data, unless you set `ELASTIC_AUDIT_METRICS_DRIVER` or your published
  `config/elastic_audit_metrics.php` contains the line above. To keep it in Elasticsearch, set
  `ELASTIC_AUDIT_METRICS_DRIVER=elasticsearch` before updating either driver: with activity logs on one of the two and
  HTTP logs on the other, updating the HTTP logs' driver first moves the data too. An application with only its HTTP
  logs in a database or files does not move. The data already in Elasticsearch is not copied.

  An application whose own metrics store is registered under `elasticsearch` is in the same position as one with
  `tsitsishvili/elastic-audit` installed. If it has no activity log store under that name, HTTP logs in a database or
  files are enough to move its data.

  After the update, `elastic-audit:health` shows where performance data goes. On the database it fails until the new
  tables exist. On files the first write creates the directory, and the directory check fails only when the directory
  cannot be created or written to, or is more open than configured.
- Applications with logs in Elasticsearch have nothing to do. To add performance monitoring to a database or file
  application, update core and the driver, then run `php artisan elastic-audit:install --metrics`. On the database, run
  `php artisan migrate` if the installer did not.
- With performance monitoring enabled and no store for the driver, the health error names that driver's own package:
  update it when installed, install it when not. It lists the three packages only for a driver that is none of them.
  When another installed storage can already hold the data, the error names the `ELASTIC_AUDIT_METRICS_DRIVER` value to
  set instead of a package.
- The installer: with only Performance chosen on the core alone, an interactive run asks which storage to install, where
  it fetched the Elasticsearch driver unasked. A database-only or file-only application gets its own storage without a
  question. When the storage chosen for performance data is installed in a version too old to hold them, its package is
  required again. `--all` with `--metrics-driver` sets Performance up in that storage.
- **`elastic-audit:install --all` now sets up Performance and PHP profiles** for an application whose only storage is the
  database or files, once that driver can hold them. A deployment that re-runs `--all` turns performance monitoring on
  after the driver update.
- The installer's "installed but not used" line also names `ELASTIC_AUDIT_METRICS_DRIVER`.
- On a store that returns no percentile per chart bucket, the overview chart leaves out the p95 line, and a function's
  sparkline and trend chart show calls per bucket, labelled as calls. `MetricsStore` documents a trend point's `p75_ms`
  as `?float`.
- The Performance pages say "Failed to query Elasticsearch" only when the metrics driver is `elasticsearch`, and the
  profile page shows "Not indexed by Elasticsearch." for that driver only. Applications that published the views with
  `--tag=elastic-audit-views` keep the previous pages until they publish them again.
- `Support\HealthReport` records an entry identical to one already recorded only once.

### Fixed

- After fetching a package, the installer's second run keeps every `--storage` value it was given. A storage named with
  `--storage` could end up holding the activity or HTTP logs, or the performance data, once the installer restarted
  itself.

## [1.4.0] - 2026-12-24

### Added

- The MCP tools `summarize_http_logs` and `summarize_activity` count the HTTP log and the activity log for a time
  window instead of listing them: totals and failures, for HTTP also timeouts, status classes, directions, latency and
  the top providers, for activity the top actions and actor types, and with `timeline` the counts per hour or day.
  They work on every storage driver without a driver update. Without `from` and `to` they cover the last 24 hours. A
  window is at most 3,660 days, and at most 92 days with a timeline. See [MCP Server](MCP.md#tools).
- Test kit: `HttpLogStoreContractTest` and `ActivityLogStoreContractTest` each gained
  `test_overview_counts_only_what_the_filters_keep` and `test_overview_counts_only_what_the_window_holds`, which a
  custom store that extends them now runs. `InMemoryHttpLogStore` and `InMemoryActivityLogStore` record the filters of
  each `overview()` call in `$overviewCalls`.
- HTTP and activity log entries carry `source.app`, `source.runtime` (`http`, `queue`, `schedule` or `cli`) and
  `source.name` (`{app}:{runtime}`, or the runtime alone), next to `service` and `execution`, which are unchanged. See
  [Event Source](AUDIT_LOGS.md#event-source).
- The `elastic_audit.source_app` setting (`ELASTIC_AUDIT_SOURCE_APP`, else `LOG_SOURCE_APP`) names the application, in a
  new `config/elastic_audit.php` published with `--tag=elastic-audit` or `--tag=elastic-audit-config`.
- `SourceContext::useRuntime()` and `SourceContext::asRuntime()` declare the runtime where detection cannot read it,
  such as a command that cron invokes.
- Both dashboards filter by exact source, source app and source runtime, show the source on the lists and detail pages,
  and break the overviews down by it: "Top sources" for HTTP, "By source" for activity.
- The MCP search and summary tools take `source_name`, `source_app` and `source_runtime`. Search results and `get_event`
  include `source`, the summaries return `sources`, and `list_filter_values` returns `source_names`, `source_apps` and
  `source_runtimes`.
- `elastic-audit:health` reports the source app, or says that none is set.
- Storage contract: stores accept the filter keys `source`, `source_app` and `source_runtime`, `filterOptions()` also
  returns `source_names` (up to 200), `source_apps` (50) and `source_runtimes` (10), and `HttpLogOverview` and
  `ActivityLogOverview` take a last argument `sources` (default `[]`). A custom store written for the previous contract
  keeps working: when its `filterOptions()` has no `source_names`, the lists leave out the three source filters and show
  the source as plain text, and the overviews say "No source data yet." The detail pages still link the source, and the
  MCP source arguments narrow nothing on such a store. It should add all of these.
- Test kit: the contract tests gained `test_overview_counts_the_sources`,
  `test_overview_counts_sources_only_within_the_filters`, three source cases of `test_each_filter_narrows_the_results`
  and assertions in `test_filter_options_list_distinct_values`, which a custom store that extends them now runs. The
  in-memory stores filter by the source keys and list their values, and `LogDataFactory::source()` takes `sourceApp` and
  `sourceRuntime`.

### Changed

- The activity list has an entity type filter, and its actor and entity cells link to the list filtered by that value,
  so an entity's cell opens its history. The action is a link to the detail page, which makes the page reachable from
  the keyboard.
- The activity detail page leads with the entity, the action and who did it. Its details link the actor, entity,
  application, execution name and request ID to the matching activity, and show the event ID. The change table marks
  the old and new values, counts the changed fields, and says when an event recorded no previous value.
- The activity overview's fourth card shows the top action and its count and opens that action's events; the number of
  distinct actions moved to the "Top actions" heading. Breakdown rows show each value's share of the events.
- Breakdown links on the HTTP and activity overviews keep the overview's time window, like the stat cards. They opened
  the unfiltered list before. Applications that published the views with `--tag=elastic-audit-views` keep the previous
  pages until they publish them again.
- HTTP log documents are schema version 6 and activity documents version 5 (they were 5 and 4).
- Composer: this release conflicts with `tsitsishvili/elastic-audit` below 7.1, `tsitsishvili/audit-database` below 1.3
  and `tsitsishvili/audit-file` below 1.2.
- **Upgrade in this order.**
  1. Run the storage driver's upgrade step first. Elasticsearch: `php artisan http-logs:create-index` and
     `php artisan activity-logs:create-index`, then `php artisan elastic-audit:health`
     ([Upgrade Guide](https://github.com/tsitsishvili/elastic-audit/blob/main/UPGRADE.md)). Database: re-run
     `php artisan elastic-audit:install`, then `php artisan migrate` and `php artisan elastic-audit:health`
     ([audit-database README](https://github.com/tsitsishvili/audit-database#readme)). Files: nothing
     ([audit-file README](https://github.com/tsitsishvili/audit-file#readme)).
  2. Move queue workers to the new code with or before the web processes. No Elastic Audit job queued by 1.4 (HTTP log,
     activity, metrics or profile) can be read by a 1.3 worker: it lands in `failed_jobs`, and `queue:retry` recovers it
     once the worker is updated. This covers the workers of every queue these settings name: `http_logs.queue`
     (`HTTP_LOGS_QUEUE`), `activity_logs.queue` (`ACTIVITY_LOGS_QUEUE`), `elastic_audit_metrics.queue`
     (`ELASTIC_AUDIT_METRICS_QUEUE`) and `elastic_audit_metrics.profiles.queue` (`ELASTIC_AUDIT_PROFILES_QUEUE`).
  3. Set `ELASTIC_AUDIT_SOURCE_APP` per deployment and rebuild the config cache.
  4. An application that published the dashboard views publishes them again.

## [1.3.0] - 2026-12-24

### Added

- PHP 8.6 is supported and tested in CI. It needs Laravel 13: on PHP 8.6, Laravel 12 (through 12.78.0) fails as soon
  as a session starts, so CI leaves out the lowest-dependencies run there. The `^8.2` constraint already allowed
  PHP 8.6, and no code needed to change.
- A [File Storage](AUDIT_LOGS.md#file-storage) section in the Audit Logs guide: setup, the files, retention and
  pruning, the health checks and how the file driver differs from the others, with the `audit_file.php` keys in the
  configuration reference.

### Security

- The MCP access callback allows a source only by returning `true`. A truthy value that is not `true` was accepted
  before, so a callback that returned the user, or a `Gate::inspect()` response that denied, let everyone it was asked
  about read that source. A callback that returns `1` or another truthy value must now return a boolean; until it
  does, those people see no tools.
- `elastic_audit_mcp.token_ability` (`ELASTIC_AUDIT_MCP_TOKEN_ABILITY`, empty by default) names an ability (Sanctum)
  or scope (Passport) the caller's token must carry, for example `mcp:use`. Without it, any token the route's guard
  accepts works on the MCP route, including one issued for another purpose. `elastic-audit:health` says when no
  ability is required, and names the ability when one is. See
  [Accept only tokens issued for MCP](MCP.md#accept-only-tokens-issued-for-mcp).
- The client name in the MCP audit record, which the client reports about itself, is stored without control and
  format characters and cut at 100 bytes. It had no limit.
- The MCP tool `get_event` returns an HTTP entry through a list of fields, like the other tools, instead of
  everything but `_id`, `request` and `response`. The fields the package stores are all listed, so its answers are
  unchanged; a field a custom storage driver adds is no longer sent to the assistant.

### Changed

- `elastic-audit:health` says what an MCP route without auth middleware means: unless another middleware logs people
  in, the route answers without a login.
- The MCP guide says that access is per source and not per record or tenant, and that the route's `throttle` counts
  only requests that logged in.
- Rows of the HTTP and activity lists open their detail page through a `data-href` attribute and one shared listener
  in the layout, instead of an inline `onclick` handler built from the row URL. The links inside a row no longer carry
  an inline `onclick` either. Applications that published the views with `elastic-audit-views` keep the inline
  handlers until they republish them.
- The guides, the agent resources and the security policy cover the file driver wherever they covered the database
  driver. Every guide links to the others and to each driver's README, and the README lists the drivers with their
  setup guides and every document.

### Fixed

- The HTTP, activity and Performance overview pages and the functions page no longer return a 500 error for an
  array-valued `from` or `to` (`?from[]=x`); such a value is ignored, like the other filters.
- The guides and the agent resources said the trace page needs the Elasticsearch driver. Trace search and the trace
  page stay available without a metrics store and show HTTP and activity rows; only the timed spans need one.
- The `composer.local.json` example in the contributing guide gave audit-core a version that does not satisfy the
  drivers' `^1.2` constraint.

## [1.2.0] - 2026-12-22

### Added

- `php artisan elastic-audit:install` works from `tsitsishvili/audit-core` alone. It runs `composer require` for the
  storage picked, or named for a chosen log by `--http-driver=` / `--activity-driver=`, for
  `tsitsishvili/elastic-audit` when Performance or PHP profiles need a metrics store, and for `laravel/mcp:^1.3` when
  the MCP server needs it, then finishes the setup in a second process. A failed `composer require` leaves the
  application as it was.
- A storage checklist in the installer. It offers every first-party storage, with the installed ones ticked, and more
  than one can be picked for different storage per environment.
- Installer options `--storage=` (install a storage without making it the default for any log) and `--composer=` (path
  to the Composer binary). `--after-fetch=` is internal: the installer sets it when it restarts itself. `--env` is
  handed on to the second process, so both use the same environment file.
- `elastic-audit:install --all` leaves out Performance and PHP profiles when `--storage=` names the storage that holds
  them. `--metrics` and `--profiles` still set them up.

### Changed

- `elastic-audit:install --metrics` and `--profiles` fetch the Elasticsearch driver instead of failing when the metrics
  driver is `elasticsearch` and it has no store.
- The installer's feature checklist lists Performance and PHP profiles without a metrics store too, when the metrics
  driver is `elasticsearch`. A checklist run in an application without one now writes both switches,
  `ELASTIC_AUDIT_METRICS_ENABLED` and `ELASTIC_AUDIT_PROFILES_ENABLED`, to `.env`: `false` unless ticked.
- An interactive run of the installer asks which storage to install when a chosen activity or HTTP log has no driver
  option, until all three first-party storages are installed.
- Every run of the installer lists, under "What's left", the enabled log subsystems that nothing stores. A storage
  ticked or named with `--storage=` that this environment does not use is listed there too.
- The installer leaves alone a log subsystem that uses a store registered by the application itself, unless its driver
  option is given.
- The README, the guides, the agent resources and the config comments list `file` (`tsitsishvili/audit-file`) as a
  storage driver next to `elasticsearch` and `database`.

## [1.1.1] - 2026-12-19

### Security

- Captured query statements no longer show a literal's contents on a MySQL connection with `NO_BACKSLASH_ESCAPES` in its
  `sql_mode` or a PostgreSQL server with `standard_conforming_strings` off. Capture reads a MySQL connection's `modes`
  (or `strict`, for which Laravel sets its own modes) to tell whether a backslash escapes. When that stays unknown
  (neither is configured, or a combination mode such as `ORACLE` is, and always on PostgreSQL) and a backslash before a
  quote makes the two readings differ, or when a quote or block comment never closes under the reading used, the
  statement keeps only its leading keyword, and its fingerprint is taken from that keyword. A backslash no longer
  escapes the closing backtick of an identifier.
- A scheduled task's fingerprint is now an HMAC of its description or command under a key derived from `APP_KEY`, not a
  plain SHA-256 that anyone reading the metrics could use to confirm a guess at a command holding a secret. Fingerprints
  stay stable while `APP_KEY` does and change when it is rotated. Without an application key no fingerprint is stored.
- Outbound HTTP paths now replace more token-like segments with `{id}`: random-looking letters without digits
  (`/reset/VjlceNaSrIVR`), segments shorter than eight characters that mix letters and digits (`/s/x9Kq2`), and dates.
  A short name with one number in it (`v2`, `oauth2`, `i18n`) and camelCase method names (`getChatId`) are kept. `;`
  matrix parameters (`;jsessionid=...`) are dropped from every segment.

## [1.1.0] - 2026-12-19

### Added

- The APM data objects and their records (`MetricData`, `ProfileData` and the stored layout) now live in core, so a
  storage driver implements them without owning their shape.
- A test kit under `Tsitsishvili\ElasticAudit\Testing`: a Testbench `TestCase` that registers the core provider and a
  driver's providers, in-memory HTTP and activity log stores, a log data factory, fixtures, and the
  `HttpLogStoreContractTest` and `ActivityLogStoreContractTest` suites that every driver extends.
- The Performance dashboard's views now ship with core (`resources/views/metrics`), and the core service provider
  publishes every view under the `elastic-audit-views` tag.
- CI, contribution and security documents, and the HTTP, activity and MCP guides now live in this repository.

- `elastic-audit:health` checks performance monitoring in core: the capture, trace and profile settings, the profiler
  extension, and an error when metrics are enabled but the configured driver has no metrics store.

- `MetricsStore` and `ProfileStore`, the storage contracts for application performance metrics and profiles, with the
  `MetricsOverview` result objects, the `AuditStores::metrics()` and `profiles()` registry entries (selected by
  `elastic_audit_metrics.driver`, default `elasticsearch`), in-memory test stores, `LogDataFactory::metric()` and
  `profile()`, and the `MetricsStoreContractTest` and `ProfileStoreContractTest` suites that every driver extends.
- Application performance monitoring (APM) lives in core: capture (recorder, listeners, middleware, profilers, outgoing
  trace propagation, the `Performance` facade), the `LogMetricBatchJob` and `LogProfileJob` queue jobs,
  `config/elastic_audit_metrics.php` (publish tags `elastic-audit-metrics` and `elastic-audit`), the Performance
  dashboard and trace search, the `elastic-audit:metrics:prune` and `elastic-audit:profiles:prune` commands, and the
  [Metrics Guide](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md). It needs a metrics store;
  `tsitsishvili/elastic-audit` provides the Elasticsearch one.
- `Support\Apm::available()`: performance monitoring is active only when metrics are enabled and a store is registered
  for `elastic_audit_metrics.driver`. Otherwise capture is inert and the prune commands print a message and exit 0.
- `elastic_audit_metrics.driver` (`ELASTIC_AUDIT_METRICS_DRIVER`, default `elasticsearch`) selects the metrics store. It
  is not `elastic_audit_metrics.profiles.driver`, which picks the profiler extension.

### Changed

- The Performance dashboard (overview, transactions, functions, trace and profile pages, and trace search) is served by
  core from the configured `MetricsStore` and `ProfileStore`. The Performance pages need APM to be
  available. Trace search and the trace page stay available whenever the dashboard is enabled: without APM the trace
  page shows HTTP and activity rows with a notice. `TraceSpanSource` is bound to the metrics store at boot only when APM
  is available.
- The performance overview view receives `$overview` (a `MetricsOverview`) instead of `$data`; applications that
  published the metrics views must republish them with `elastic-audit-views`.
- The error shown when `elastic-audit:install` is run with `--metrics` or `--profiles` and no Elasticsearch driver is
  installed now names `tsitsishvili/elastic-audit`.

### Fixed

- The MCP route no longer fails with `Auth guard [api] is not defined.` in applications without an `api` guard. It
  authenticates through the guard named by the MCP configuration, and rejects a request with an error that says so when
  none is defined.
