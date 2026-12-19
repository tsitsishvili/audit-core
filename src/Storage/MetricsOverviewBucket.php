<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Storage;

final class MetricsOverviewBucket
{
    /**
     * @param  string  $start  Bucket start in the requested zone, format 'Y-m-d\TH:i:s.vP'.
     * @param  ?float  $p95Ms  Null when the bucket is empty or the store cannot compute it per bucket.
     */
    public function __construct(
        public readonly string $start,
        public readonly int $count,
        public readonly int $failures,
        public readonly ?float $p95Ms,
    ) {}
}
