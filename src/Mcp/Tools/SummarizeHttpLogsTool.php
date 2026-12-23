<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverviewBucket;

#[IsReadOnly]
final class SummarizeHttpLogsTool extends SummaryTool
{
    protected string $name = 'summarize_http_logs';

    protected string $description = 'Count the HTTP log instead of listing it: totals, failures, timeouts, status classes, directions, average and p95 latency, and the 20 providers with the most entries, for one time window. '
        .'Takes the filters of search_http_logs. Without from and to it covers the last 24 hours; the answer states the window it used. Pass success=false to rank providers by failed calls, and timeline=true for counts over time.';

    public function schema(JsonSchema $schema): array
    {
        return SearchHttpLogsTool::filterSchema($schema) + [
            'timeline' => $schema->boolean()->description('Pass true to add counts over time: per hour for a window of up to 48 hours, per day beyond. Needs a window of at most 92 days.'),
        ];
    }

    protected function sources(): array
    {
        return [DashboardAccess::HTTP];
    }

    protected function filterRules(): array
    {
        return SearchHttpLogsTool::filterRules();
    }

    protected function storeFilters(array $arguments): array
    {
        return Arr::only($arguments, SearchHttpLogsTool::FILTERS);
    }

    protected function summarise(array $filters): array
    {
        $overview = app(HttpLogStore::class)->overview($filters);

        $summary = [
            'total'          => $overview->total,
            'success'        => $overview->successCount,
            'failed'         => max(0, $overview->total - $overview->successCount),
            'timeouts'       => $overview->timeoutCount,
            'status_classes' => $overview->statusClasses,
            'directions'     => $overview->directions,
            'latency_ms'     => ['avg' => self::ms($overview->latencyAvgMs), 'p95' => self::ms($overview->latencyP95Ms)],
            'providers'      => array_map(fn (array $row): array => [
                'provider'       => $row['provider'],
                'count'          => $row['count'],
                'latency_avg_ms' => self::ms($row['latency_avg_ms']),
            ], $overview->providers),
        ];

        $buckets = array_map(fn (HttpLogOverviewBucket $bucket): array => [
            'start'          => $bucket->start,
            'count'          => $bucket->count,
            'status_classes' => $bucket->statusClasses,
            'latency_avg_ms' => self::ms($bucket->latencyAvgMs),
            'latency_p95_ms' => self::ms($bucket->latencyP95Ms),
        ], $overview->buckets);

        return [$summary, $buckets];
    }
}
