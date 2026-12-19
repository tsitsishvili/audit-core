<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing;

use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Records\MetricRecord;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverview;

/**
 * Test double that keeps what was written and answers the reads a test usually needs.
 */
final class InMemoryMetricsStore implements MetricsStore
{
    public int $pruneResult = 0;

    /** @var list<MetricData> */
    public array $written = [];

    public ?MetricsOverview $overview = null;

    public function writeMany(iterable $items): void
    {
        foreach ($items as $item) {
            $this->written[] = $item;
        }
    }

    public function overview(array $filters): MetricsOverview
    {
        return $this->overview ?? MetricsOverview::empty();
    }

    public function functions(array $filters, int $size = 10): array
    {
        return [];
    }

    public function functionStatistics(
        array $filters,
        int $size = 50,
        int $minimumCalls = 3,
        string $sort = self::SORT_SELF,
    ): array {
        return [];
    }

    public function transactions(
        array $filters,
        int $page,
        int $perPage,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        return ['hits' => [], 'total' => 0];
    }

    public function filterOptions(): array
    {
        return ['types' => [], 'services' => []];
    }

    public function trace(string $traceId): array
    {
        $hits = [];

        foreach ($this->written as $data) {
            if ($data->traceId === $traceId) {
                $hits[] = MetricRecord::fromData($data) + ['_id' => $data->eventId];
            }
        }

        usort($hits, static fn (array $a, array $b): int => strcmp((string) $a['@timestamp'], (string) $b['@timestamp']));

        return ['hits' => $hits, 'total' => count($hits)];
    }

    public function prune(): int
    {
        return $this->pruneResult;
    }
}
