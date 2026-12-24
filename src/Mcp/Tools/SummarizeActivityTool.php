<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverviewBucket;

#[IsReadOnly]
final class SummarizeActivityTool extends SummaryTool
{
    protected string $name = 'summarize_activity';

    protected string $description = 'Count the activity log instead of listing it: totals, failures, the 20 most frequent actions and the 10 most frequent actor types, for one time window. '
        .'Takes the filters of search_activity. Without from and to it covers the last 24 hours; the answer states the window it used. Pass timeline=true for counts over time.';

    public function schema(JsonSchema $schema): array
    {
        return SearchActivityTool::filterSchema($schema) + [
            'timeline' => $schema->boolean()->description('Pass true to add counts over time: per hour for a window of up to 48 hours, per day beyond. Needs a window of at most 92 days.'),
        ];
    }

    protected function sources(): array
    {
        return [DashboardAccess::ACTIVITY];
    }

    protected function filterRules(): array
    {
        return SearchActivityTool::filterRules();
    }

    protected function storeFilters(array $arguments): array
    {
        return ['exclude_action_prefix' => self::EXCLUDED_ACTION_PREFIX] + Arr::only($arguments, SearchActivityTool::FILTERS);
    }

    protected function summarise(array $filters): array
    {
        $overview = app(ActivityLogStore::class)->overview($filters);

        $summary = [
            'total'   => $overview->total,
            'success' => $overview->successCount,
            'failed'  => $overview->failureCount,
            'actions' => array_map(fn (array $row): array => [
                'action' => (string) $row['action'],
                'count'  => (int) $row['count'],
            ], $overview->actions),
            'distinct_actions' => $overview->distinctActions,
            'actor_types'      => $overview->actorTypes,
        ];

        $buckets = array_map(fn (ActivityLogOverviewBucket $bucket): array => [
            'start'   => $bucket->start,
            'success' => $bucket->successCount,
            'failed'  => $bucket->failureCount,
        ], $overview->buckets);

        return [$summary, $buckets];
    }
}
