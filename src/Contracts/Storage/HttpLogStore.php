<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Contracts\Storage;

use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;

interface HttpLogStore
{
    public function write(HttpLogData $data): void;

    /**
     * @param  iterable<HttpLogData>  $items
     */
    public function writeMany(iterable $items): void;

    /**
     * @param  array<string, mixed>  $filters  `source`, `source_app` and `source_runtime` match exactly; empty is ignored
     * @return array{hits: list<array<string, mixed>>, total: int}
     */
    public function search(
        array $filters,
        int $page = 1,
        int $perPage = 25,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array;

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $eventId): ?array;

    /**
     * @param  array<string, mixed>  $filters  `source`, `source_app` and `source_runtime` match exactly; empty is ignored
     */
    public function overview(array $filters): HttpLogOverview;

    /**
     * A store on the previous contract returns no source keys; the lists then offer no source filters.
     *
     * @return array{providers: list<string>, event_types: list<string>, services: list<string>, executions: list<string>, source_names?: list<string>, source_apps?: list<string>, source_runtimes?: list<string>}
     */
    public function filterOptions(): array;

    /**
     * Deletes records whose retention has expired; returns the number deleted.
     */
    public function prune(): int;
}
