<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Storage;

final class MetricsOverview
{
    /**
     * @param  list<array{key: string, count: int}>  $byType  count desc, max 20
     * @param  list<array{key: string, avg_ms: float}>  $slowest  avg desc, max 10
     * @param  list<MetricsOverviewBucket>  $buckets
     */
    public function __construct(
        public readonly int $total,
        public readonly int $failures,
        public readonly int $profiled,
        public readonly ?float $averageMs,
        public readonly ?float $p50Ms,
        public readonly ?float $p95Ms,
        public readonly ?float $p99Ms,
        public readonly array $byType,
        public readonly array $slowest,
        public readonly array $buckets,
    ) {}

    public static function empty(): self
    {
        return new self(0, 0, 0, null, null, null, null, [], [], []);
    }
}
