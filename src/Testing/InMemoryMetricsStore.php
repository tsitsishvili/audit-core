<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing;

use Throwable;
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

    /** @var list<array<string, mixed>> Returned by functionStatistics(), whatever is asked. */
    public array $functionStatistics = [];

    /** Thrown by every read while set, to show how a caller reports a storage that is down. */
    public ?Throwable $failure = null;

    public function writeMany(iterable $items): void
    {
        foreach ($items as $item) {
            $this->written[] = $item;
        }
    }

    public function overview(array $filters): MetricsOverview
    {
        $this->failIfAsked();

        return $this->overview ?? MetricsOverview::empty();
    }

    public function functions(array $filters, int $size = 10): array
    {
        $this->failIfAsked();

        return [];
    }

    public function functionStatistics(
        array $filters,
        int $size = 50,
        int $minimumCalls = 3,
        string $sort = self::SORT_SELF,
    ): array {
        $this->failIfAsked();

        return $this->functionStatistics;
    }

    public function transactions(
        array $filters,
        int $page,
        int $perPage,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        $this->failIfAsked();

        return ['hits' => [], 'total' => 0];
    }

    public function filterOptions(): array
    {
        $this->failIfAsked();

        return ['types' => [], 'services' => []];
    }

    public function trace(string $traceId): array
    {
        $this->failIfAsked();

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

    private function failIfAsked(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
