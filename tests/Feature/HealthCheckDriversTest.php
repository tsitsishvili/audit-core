<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Tsitsishvili\ElasticAudit\Console\ElasticAuditHealthCommand;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class HealthCheckDriversTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $stores = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => new InMemoryHttpLogStore);
        $stores->extend(AuditStores::ACTIVITY, 'memory', fn () => new InMemoryActivityLogStore);

        config([
            'http_logs.enabled'             => true,
            'activity_logs.enabled'         => true,
            'elastic_audit_metrics.enabled' => false,
        ]);
    }

    public function test_the_command_description_names_no_storage_driver(): void
    {
        $description = (new ElasticAuditHealthCommand)->getDescription();

        $this->assertStringContainsString('each storage driver in use', $description);
        $this->assertStringNotContainsString('Elasticsearch', $description);
    }

    public function test_health_prints_no_database_lines_when_no_subsystem_uses_the_database(): void
    {
        config(['http_logs.driver' => 'memory', 'activity_logs.driver' => 'memory']);

        $this->artisan('elastic-audit:health', ['--all' => true])
            ->doesntExpectOutputToContain('Database connection')
            ->doesntExpectOutputToContain('database driver')
            ->assertSuccessful();
    }
}
