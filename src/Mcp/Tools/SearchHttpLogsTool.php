<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\DashboardAccess;
use Tsitsishvili\ElasticAudit\Mcp\DocumentShaper;

#[IsReadOnly]
final class SearchHttpLogsTool extends AuditTool
{
    /**
     * The arguments passed to the store as filters.
     *
     * @internal Shared with the summary tools; not part of the package API.
     */
    public const FILTERS = [...self::STRING_FILTERS, 'direction', 'success', 'timeout'];

    private const STRING_FILTERS = [
        'provider', 'event_type', 'status_class', 'entity_id', 'request_id', 'external_id',
        'trace_id', 'service', 'execution_type', 'execution_name',
        'source_name', 'source_app', 'source_runtime',
    ];

    protected string $name = 'search_http_logs';

    protected string $description = 'Search the HTTP log: incoming requests and calls to third-party services, with status, latency and outcome. '
        .'Newest first. Bodies, headers and full URLs are never included. All filters are exact matches.';

    public function schema(JsonSchema $schema): array
    {
        return self::filterSchema($schema) + [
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
            'provider'       => $schema->string()->description('Third-party provider name, for example stripe.'),
            'event_type'     => $schema->string()->description('Event type, for example payment.create.'),
            'direction'      => $schema->string()->enum(['incoming', 'outgoing'])->description('Incoming requests or outgoing third-party calls.'),
            'status_class'   => $schema->string()->description('Status class, for example 2xx, 4xx or 5xx.'),
            'entity_id'      => $schema->string()->description('Related entity ID, as a string.'),
            'request_id'     => $schema->string()->description('Request ID.'),
            'external_id'    => $schema->string()->description('The third party\'s own reference ID.'),
            'trace_id'       => $schema->string()->description('Trace ID, to see the calls of one request.'),
            'service'        => $schema->string()->description('Service that recorded the entry.'),
            'execution_type' => $schema->string()->description('Where it ran, for example http, queue, schedule or console.'),
            'execution_name' => $schema->string()->description('Route, job or command name.'),
            'source_name'    => $schema->string()->description('Exact source, for example api:queue.'),
            'source_app'     => $schema->string()->description('Application that recorded the entry, as configured.'),
            'source_runtime' => $schema->string()->description('Runtime: http, queue, schedule or cli.'),
            'success'        => $schema->boolean()->description('Only successful (true) or failed (false) entries.'),
            'timeout'        => $schema->boolean()->description('Pass true to see only timed-out calls.'),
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
            'direction' => 'nullable|in:incoming,outgoing',
            'success'   => 'nullable|boolean',
            'timeout'   => 'nullable|boolean',
            'from'      => 'nullable|string|date',
            'to'        => 'nullable|string|date|after_or_equal:from',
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
        return [DashboardAccess::HTTP];
    }

    protected function rules(): array
    {
        return self::filterRules() + [
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ];
    }

    protected function answer(array $arguments, array $allowed): array
    {
        [$page, $perPage] = $this->pagination($arguments);

        $found = app(HttpLogStore::class)->search(
            ['timezone' => config('app.timezone')]
                + $this->dateRange($arguments)
                + self::storeFilters($arguments),
            $page,
            $perPage,
        );

        return [
            'result' => [
                'total'    => $found['total'],
                'page'     => $page,
                'per_page' => $perPage,
                'results'  => array_map(DocumentShaper::httpSummary(...), $found['hits']),
            ],
            'count'  => count($found['hits']),
            'hidden' => [],
        ];
    }
}
