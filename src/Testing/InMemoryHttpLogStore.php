<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing;

use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;

/**
 * Test double that keeps records in memory, keyed by event_id.
 */
final class InMemoryHttpLogStore implements HttpLogStore
{
    /** @var array<string, array<string, mixed>> */
    public array $records = [];

    public ?HttpLogOverview $overview = null;

    /** @var list<array<string, mixed>> the filters of every overview() call, in order */
    public array $overviewCalls = [];

    public int $pruneResult = 0;

    public function write(HttpLogData $data): void
    {
        $this->records[$data->eventId] = HttpLogRecord::fromData($data) + ['_id' => $data->eventId];
    }

    public function writeMany(iterable $items): void
    {
        foreach ($items as $item) {
            $this->write($item);
        }
    }

    public function search(
        array $filters,
        int $page = 1,
        int $perPage = 25,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        $paths = [
            'request_id'     => 'request_id',
            'trace_id'       => 'trace.id',
            'event_id'       => 'event_id',
            'provider'       => 'provider',
            'source'         => 'source.name',
            'source_app'     => 'source.app',
            'source_runtime' => 'source.runtime',
        ];

        $hits = array_filter($this->records, function (array $record) use ($filters, $paths): bool {
            foreach ($paths as $key => $path) {
                $wanted = $filters[$key] ?? null;

                if ($wanted === null || $wanted === '' || $wanted === []) {
                    continue;
                }

                if ((string) data_get($record, $path) !== (string) $wanted) {
                    return false;
                }
            }

            return true;
        });

        usort($hits, fn (array $a, array $b): int => strcmp((string) $b['@timestamp'], (string) $a['@timestamp']));

        return [
            'hits'  => array_slice($hits, (max($page, 1) - 1) * $perPage, $perPage),
            'total' => count($hits),
        ];
    }

    public function find(string $eventId): ?array
    {
        return $this->records[$eventId] ?? null;
    }

    public function overview(array $filters): HttpLogOverview
    {
        $this->overviewCalls[] = $filters;

        return $this->overview ?? HttpLogOverview::empty();
    }

    public function filterOptions(): array
    {
        return [
            'providers'       => [],
            'event_types'     => [],
            'services'        => [],
            'executions'      => [],
            'source_names'    => $this->distinct('source.name'),
            'source_apps'     => $this->distinct('source.app'),
            'source_runtimes' => $this->distinct('source.runtime'),
        ];
    }

    public function prune(): int
    {
        return $this->pruneResult;
    }

    /**
     * @return list<string>
     */
    private function distinct(string $path): array
    {
        return collect($this->records)->pluck($path)->whereNotNull()->unique()->values()->all();
    }
}
