<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services;

use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;

/** Answers trace span reads from whichever metrics store the application is configured with. */
final readonly class MetricsStoreTraceSpanSource implements TraceSpanSource
{
    public function __construct(private MetricsStore $store) {}

    public function forTrace(string $traceId): array
    {
        return $this->store->trace($traceId);
    }
}
