<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class StorageDriverCommandsTest extends TestCase
{
    public function test_prune_uses_the_configured_store(): void
    {
        $http                  = new InMemoryHttpLogStore;
        $http->pruneResult     = 5;
        $activity              = new InMemoryActivityLogStore;
        $activity->pruneResult = 7;

        $stores = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => $http);
        $stores->extend(AuditStores::ACTIVITY, 'memory', fn () => $activity);
        config(['http_logs.driver' => 'memory', 'activity_logs.driver' => 'memory']);

        $this->artisan('http-logs:prune')->expectsOutput('Deleted 5 records.')->assertExitCode(0);
        $this->artisan('activity-logs:prune')->expectsOutput('Deleted 7 records.')->assertExitCode(0);
    }

    public function test_prune_reports_store_failure(): void
    {
        $stub = new class implements HttpLogStore
        {
            public function write(HttpLogData $data): void {}

            public function writeMany(iterable $items): void {}

            public function search(array $filters, int $page = 1, int $perPage = 25, string $sortField = '@timestamp', string $sortDir = 'desc'): array
            {
                return ['hits' => [], 'total' => 0];
            }

            public function find(string $eventId): ?array
            {
                return null;
            }

            public function overview(array $filters): HttpLogOverview
            {
                return HttpLogOverview::empty();
            }

            public function filterOptions(): array
            {
                return [];
            }

            public function prune(): int
            {
                throw new RuntimeException('boom');
            }
        };

        $this->app->make(AuditStores::class)->extend(AuditStores::HTTP, 'broken', fn () => $stub);
        config(['http_logs.driver' => 'broken']);

        $this->artisan('http-logs:prune')
            ->expectsOutput('Failed to prune HTTP logs: boom')
            ->assertExitCode(1);
    }
}
