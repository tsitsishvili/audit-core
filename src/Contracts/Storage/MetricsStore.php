<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Contracts\Storage;

use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverview;

/**
 * Stores application performance metrics: one record per transaction or span. Every `hits` entry is a
 * MetricRecord layout plus `_id` (the event id).
 */
interface MetricsStore
{
    public const SORT_SELF = 'self';

    public const SORT_TOTAL = 'total';

    public const SORT_AVERAGE = 'average';

    public const SORT_P95 = 'p95';

    public const SORT_CALLS = 'calls';

    public const TRACE_DOCUMENT_LIMIT = 1000;

    /**
     * @param  iterable<MetricData>  $items
     */
    public function writeMany(iterable $items): void;

    /**
     * Aggregates the transactions in the window.
     *
     * @param  array<string, string>  $filters
     */
    public function overview(array $filters): MetricsOverview;

    /**
     * Slowest explicitly measured application code in the window.
     *
     * @param  array<string, string>  $filters
     * @return list<array{key: string, count: int, avg_ms: float, max_ms: float, total_ms: float, exact: bool}>
     */
    public function functions(array $filters, int $size = 10): array;

    /**
     * Per-function statistics for the window, compared with the window before it.
     *
     * A trend point's `at` is the start of its bucket, an ISO 8601 instant whose exact format is the store's. Its
     * `p75_ms` is null when the store computes no percentile per bucket, and may be null when the bucket has no calls:
     * one store returns null there, another 0.0.
     *
     * @param  array<string, string>  $filters
     * @param  self::SORT_*  $sort
     * @return list<array{
     *     key: string, count: int, avg_ms: float, p75_ms: float, p95_ms: float, max_ms: float,
     *     total_ms: float, self_ms: float, trend: list<array{at: string, p75_ms: ?float, count: int}>,
     *     exact: bool, baseline_count: int, baseline_avg_ms: ?float, delta_ms: ?float,
     *     delta_pct: ?float, status: string
     * }>
     */
    public function functionStatistics(
        array $filters,
        int $size = 50,
        int $minimumCalls = 3,
        string $sort = self::SORT_SELF,
    ): array;

    /**
     * Transactions only, paginated.
     *
     * @param  array<string, string>  $filters
     * @return array{hits: list<array<string, mixed>>, total: int}
     */
    public function transactions(
        array $filters,
        int $page,
        int $perPage,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array;

    /**
     * @return array{types: list<string>, services: list<string>}
     */
    public function filterOptions(): array;

    /**
     * Every record of a trace by time, oldest first, up to TRACE_DOCUMENT_LIMIT.
     *
     * @return array{hits: list<array<string, mixed>>, total: int}
     */
    public function trace(string $traceId): array;

    /**
     * Deletes records whose retention has expired; returns the number deleted.
     */
    public function prune(): int;
}
