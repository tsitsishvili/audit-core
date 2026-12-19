# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - Unreleased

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

### Changed

- The Performance dashboard (overview, transactions, functions, trace and profile pages, and trace search) is served by
  core from the configured `MetricsStore` and `ProfileStore`. Its routes exist only when APM is available, and
  `TraceSpanSource` is bound to the metrics store at boot under the same condition.
- The error shown when `elastic-audit:install` is run with `--metrics` or `--profiles` and no Elasticsearch driver is
  installed now names `tsitsishvili/elastic-audit`.

### Fixed

- The MCP route no longer fails with `Auth guard [api] is not defined.` in applications without an `api` guard. It
  authenticates through the guard named by the MCP configuration, and rejects a request with an error that says so when
  none is defined.
