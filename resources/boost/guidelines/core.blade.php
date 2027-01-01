## Elastic Audit

Elastic Audit records third-party HTTP traffic and actor/model activity in Elasticsearch, a database or log files. HTTP
logs and activity logs are independent subsystems with separate configuration, queues, storage drivers, and dashboards.

- Set the package up with `php artisan elastic-audit:install`. One non-interactive command does a whole setup, starting
  from `tsitsishvili/audit-core` alone: `php artisan elastic-audit:install --http --http-driver=file --no-interaction`.
  Name features with `--all` or flags such as `--http`, and storage with `--http-driver=` / `--activity-driver=` /
  `--metrics-driver=`; a missing package is added with `composer require`. `--all` adds no package of its own, so it fetches neither
  `laravel/mcp` nor a metrics package. Activity logs are on by default, so give them a storage too
  (`--activity --activity-driver=file`) or set `ACTIVITY_LOGS_ENABLED=false`.
- Inspect `config/app.php`, `config/http_logs.php`, `config/activity_logs.php`, `config/elastic_audit_metrics.php`,
  `config/log_elasticsearch.php`, `config/audit_database.php`, and `config/audit_file.php` (the ones that exist) before
  changing an integration. Never edit the package files under `vendor/`.
- Each subsystem's `driver` (`HTTP_LOGS_DRIVER`, `ACTIVITY_LOGS_DRIVER`) is `elasticsearch` (default), `database` or
  `file`. Choose Elasticsearch for high volume; choose the database driver when there is no Elasticsearch cluster and volume is moderate, with
  `AUDIT_DB_CONNECTION` naming a dedicated connection so audit writes never share the application's transactions or
  load; choose the file driver (`tsitsishvili/audit-file`) only for a small application on one server. Never change the
  driver of a subsystem that already holds logs unless asked: records are not moved between stores.
- On the database driver, publish the migrations once (`--tag=elastic-audit-database`) and run `php artisan migrate`.
  On the database and file drivers, schedule `http-logs:prune` and `activity-logs:prune` daily: neither has a lifecycle
  policy. With performance monitoring on, schedule `elastic-audit:metrics:prune` and `elastic-audit:profiles:prune` too.
- Metrics, profiles and the spans on the trace page need a metrics store: `tsitsishvili/elastic-audit`,
  `tsitsishvili/audit-database` 1.4.0+ or `tsitsishvili/audit-file` 1.3.0+. `ELASTIC_AUDIT_METRICS_DRIVER` selects it
  (not the profiler `ELASTIC_AUDIT_PROFILES_DRIVER`). Unset, it is the activity logs' storage, else the HTTP logs',
  among the installed storage drivers (an unset log driver counts as `elasticsearch`); the full order is at
  https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#the-default. Database storage suits
  production, log files only small applications and development. Without a store, performance monitoring is off,
  health reports an error when metrics are enabled, and the trace page shows HTTP and activity rows only.
- Use `HttpLog::make(...)` instead of Laravel's `Http` facade when an outgoing provider request must be audited. It
  returns an `Illuminate\Http\Client\PendingRequest`, so fluent setup and single-request verbs remain available. Do not
  use Laravel `pool()` / `batch()` for audited calls because they create separate requests without this middleware.
- Pass existing backed enum cases implementing `ProviderContract`, `EventTypeContract`, and `EntityTypeContract` to
  HTTP logging APIs. Inspect the consuming application's registered enum classes and never invent enum cases.
- For incoming callbacks, use `IncomingHttpLogMiddleware` and set `third_party_*` request attributes from trusted
  application code. Never derive provider, event, or entity types from user-controlled request input.
- Use `ActivityLog::record(...)` for explicit domain events and `ActivityLoggable` for automatic Eloquent lifecycle
  events. Activity entity and actor types are free string labels.
- Give every application writing to shared aliases a stable, unique `APP_NAME`. Indexed `service.*` and `execution.*`
  fields are snapshotted before queue dispatch.
- Set `ELASTIC_AUDIT_SOURCE_APP` per deployment (for example `api`); HTTP and activity entries carry it as `source.app`
  and `source.name`. In a cron-invoked command, declare the runtime with
  `Tsitsishvili\ElasticAudit\Support\SourceContext::useRuntime(SourceContext::RUNTIME_SCHEDULE)`, or it reads `cli`.
- Raw SQL/query-builder writes bypass `ActivityLoggable`; call `ActivityLog::record(...)` explicitly with domain
  changes. Do not use `DB::listen()` as a substitute for an activity audit trail.
- Logging dispatches queued jobs. Keep the configured queue worker running and use `Bus::fake()` when asserting job
  dispatch in tests; unit tests should not require a live Elasticsearch cluster or audit database.
- Optional performance monitoring is disabled by default and needs a metrics store. When enabled it records transaction/span documents for HTTP,
  SQL, queue publish/run, commands, scheduled tasks, outbound HTTP, Redis, cache, mail, and notifications. Sampled PHP
  profiles require Excimer (recommended) or modern XHProf and are stored apart from metrics. Preserve W3C HTTP/queue
  propagation and execution-local trace state; keep both queues running and tune sampling/thresholds.
- Never add SQL bindings, HTTP bodies/headers/query strings, URL credentials, audit identifiers, or errors to metrics.
  Normalize inline SQL literals and dynamic paths, and do not instrument Elastic Audit's own internals.
- Prefer automatic function timing: `capture.functions.automatic` reads the application's own frames out of each
  captured profile as `app.function.profiled` spans, so nothing is wrapped. Coverage is `profiles.sample_rate` and
  sampling drivers report estimates. Reach for `Performance::measure()` only when a specific block needs exact
  per-call numbers on every request.
- Time application code with `Performance::measure('bounded.label', fn () => ...)`. It records an `app.function` span
  in the current transaction, nests, and passes the return value and exceptions through. Names are indexed as
  `keyword`, so never build one from user input or a record id. Profiles are sampled and answer a different question.
- Elastic Audit's delivery jobs, dashboards, and asset route are excluded automatically; never re-add them. Exclude
  application noise with `capture.http.exclude_paths`, `capture.jobs.exclude`, `capture.commands.exclude`, and
  `capture.outgoing_http.exclude_hosts`. Each suppresses the whole unit of work, so an excluded request or job stops
  producing child spans too. Patterns are `fnmatch()` with `FNM_NOESCAPE`; paths carry no leading slash.
- Complete capture or terminal indexing failures emit a sanitized `AuditOperationFailed` Laravel event. It contains no
  raw exception, headers, payloads, changes, or arbitrary metadata.
- Review redaction before capturing new headers, fields, or metadata. Treat every `redaction.allow` entry as a security
  exception because allowed values are stored in clear text.
- Payment provider bodies are stored only with `HTTP_LOGS_PAYMENT_BODY_MODE=preview`. Queued jobs are encrypted, so
  dispatching processes and workers must share `APP_KEY`. `ActivityLoggable` masks `$hidden` and encrypted-cast
  attributes unless they are listed in `$activityLogOnly`.
- Undecodable bodies default to headers plus a keyed raw-body hash. `HTTP_LOGS_UNDECODABLE_BODY_MODE=preview` stores them in
  clear text and needs explicit security review. Bodies over the 1 MB default capture cap are headers-only.
- Successful incoming callbacks are queued in terminable middleware after the response is sent. Activity jobs dispatch
  after database commit, so rolled-back changes intentionally produce no activity document.
- After infrastructure or configuration changes, run `php artisan elastic-audit:health`; it checks each subsystem's
  configured driver (Elasticsearch aliases and mappings, the database connection, tables and columns, or the log
  directories). Add `--json` for deployment automation. Use `--all` only when aliases, tables or directories for
  disabled subsystems have also been provisioned and should be checked. On Elasticsearch, install the lifecycle policy
  before creating HTTP, activity, or enabled metrics indexes on a fresh environment.
- The optional MCP server (`laravel/mcp`, `ELASTIC_AUDIT_MCP_ENABLED`) is read-only and gated by
  `ElasticAuditMcp::auth(fn (Request $request, string $source): bool)`, which is separate from `Dashboard::auth`. Without
  a callback only the `local` environment is allowed, and the callback allows only by returning `true` itself. Never
  reuse dashboard access for it, never add write tools, and never enable `include_http_bodies` without being asked. Its
  tools work with every driver; `explain_trace` includes spans only when metrics are on. Its route logs people in
  through `AuthenticateMcp` (`ELASTIC_AUDIT_MCP_GUARD`, else the app's `api` guard, else `sanctum`); keep an auth
  middleware on it, and name only guards that `config/auth.php` defines. Set `ELASTIC_AUDIT_MCP_TOKEN_ABILITY` (for
  example `mcp:use`) so that only tokens issued for MCP are accepted. See
  https://github.com/tsitsishvili/audit-core/blob/main/MCP.md.
- Finite `retentionDays` values must be `1`–`32767`; use `retainForever: true` for a permanent event and never pass both.
  Permanent documents are ignored by prune commands, but permanent storage on Elasticsearch also requires
  `log_elasticsearch.lifecycle.delete_enabled=false` because ILM deletes whole indexes independently.

@boostsnippet('Outgoing audited request', 'php')
$response = HttpLog::make(
    provider: Provider::Delivery,
    eventType: EventType::DeliveryOrderCreate,
    context: HttpLogContext::forEntity(
        entityType: EntityType::Order,
        entityId: (string) $order->getKey(),
    ),
)->post($url, $payload);
@endboostsnippet
