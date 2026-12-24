<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Mcp\DocumentShaper;

#[IsReadOnly]
final class SearchActivityTool extends AuditTool
{
    /**
     * The arguments passed to the store as filters.
     *
     * @internal Shared with the summary tools; not part of the package API.
     */
    public const FILTERS = [...self::STRING_FILTERS, 'success'];

    private const STRING_FILTERS = [
        'entity_type', 'entity_id', 'action', 'actor_type', 'actor_id',
        'service', 'execution_type', 'execution_name',
        'source_name', 'source_app', 'source_runtime', 'trace_id', 'request_id',
    ];

    protected string $name = 'search_activity';

    protected string $description = 'Search the activity log: who changed which record, when, what changed and whether it succeeded. '
        .'For the history of one record, pass entity_type and entity_id with order=asc. All filters are exact matches.';

    public function schema(JsonSchema $schema): array
    {
        return self::filterSchema($schema) + [
            'order'    => $schema->string()->enum(['asc', 'desc'])->description('By time; desc (newest first) by default.'),
            'page'     => $schema->integer()->min(1)->description('Page number, from 1.'),
            'per_page' => $schema->integer()->min(1)->max(50)->description('Results per page, 25 by default.'),
        ];
    }

    /**
     * @internal Shared with the summary tools; not part of the package API.
     *
     * @return array<string, mixed> the filter arguments, then from and to
     */
    public static function filterSchema(JsonSchema $schema): array
    {
        return [
            'entity_type'    => $schema->string()->description('Entity type, for example order.'),
            'entity_id'      => $schema->string()->description('Entity ID, as a string.'),
            'action'         => $schema->string()->description('Action name, for example order.updated.'),
            'actor_type'     => $schema->string()->description('Actor type, for example user or system.'),
            'actor_id'       => $schema->string()->description('Actor ID, as a string.'),
            'service'        => $schema->string()->description('Service that recorded the entry.'),
            'execution_type' => $schema->string()->description('Where it ran, for example http, queue, schedule or console.'),
            'execution_name' => $schema->string()->description('Route, job or command name.'),
            'source_name'    => $schema->string()->description('Exact source, for example api:queue.'),
            'source_app'     => $schema->string()->description('Application that recorded the entry, as configured.'),
            'source_runtime' => $schema->string()->description('Runtime: http, queue, schedule or cli.'),
            'trace_id'       => $schema->string()->description('Trace ID, to see the entries of one request.'),
            'request_id'     => $schema->string()->description('Request ID, to see the entries of one request.'),
            'success'        => $schema->boolean()->description('Only successful (true) or failed (false) entries.'),
            'from'           => $schema->string()->description('Earliest time. ISO 8601. Times without an offset are read in the application timezone; include the offset (e.g. Z) to be exact.'),
            'to'             => $schema->string()->description('Latest time. ISO 8601. Times without an offset are read in the application timezone; include the offset (e.g. Z) to be exact. A bare date includes the whole day.'),
        ];
    }

    /**
     * @internal Shared with the summary tools; not part of the package API.
     *
     * @return array<string, string> the rules of filterSchema()'s arguments
     */
    public static function filterRules(): array
    {
        return array_fill_keys(self::STRING_FILTERS, 'nullable|string|max:200') + [
            'success' => 'nullable|boolean',
            'from'    => 'nullable|string|date',
            'to'      => 'nullable|string|date|after_or_equal:from',
        ];
    }

    /**
     * @internal Shared with the summary tools; not part of the package API.
     *
     * @param  array<string, mixed>  $arguments  validated arguments
     * @return array<string, mixed> the store filters of FILTERS
     */
    public static function storeFilters(array $arguments): array
    {
        $filters = Arr::only($arguments, self::FILTERS);

        // The stores call it `source`; to this server a source is the log being read.
        if (array_key_exists('source_name', $filters)) {
            $filters['source'] = Arr::pull($filters, 'source_name');
        }

        return $filters;
    }

    protected function sources(): array
    {
        return [DashboardAccess::ACTIVITY];
    }

    protected function rules(): array
    {
        return self::filterRules() + [
            'order'    => 'nullable|in:asc,desc',
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ];
    }

    protected function answer(array $arguments, array $allowed): array
    {
        [$page, $perPage] = $this->pagination($arguments);

        $found = app(ActivityLogStore::class)->search(
            ['exclude_action_prefix' => self::EXCLUDED_ACTION_PREFIX, 'timezone' => config('app.timezone')]
                + $this->dateRange($arguments)
                + self::storeFilters($arguments),
            $page,
            $perPage,
            '@timestamp',
            $arguments['order'] ?? 'desc',
        );

        return [
            'result' => [
                'total'    => $found['total'],
                'page'     => $page,
                'per_page' => $perPage,
                'results'  => array_map(DocumentShaper::activity(...), $found['hits']),
            ],
            'count'  => count($found['hits']),
            'hidden' => [],
        ];
    }
}
