<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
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

    public function test_health_reports_metrics_enabled_without_a_store(): void
    {
        config(['elastic_audit_metrics.enabled' => true, 'elastic_audit_metrics.driver' => 'database']);

        $message = 'Performance monitoring is enabled, but the [database] driver has no metrics store. '
            .'Install tsitsishvili/elastic-audit or set ELASTIC_AUDIT_METRICS_DRIVER.';

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain($message)
            ->assertFailed();

        $this->assertSame(1, Artisan::call('elastic-audit:health', ['--json' => true]));
        $result = json_decode(Artisan::output(), true);

        $this->assertFalse($result['ok']);
        $this->assertContains($message, array_column($result['checks'], 'message'));
    }

    public function test_capture_settings_are_checked_by_core(): void
    {
        $this->useInMemoryMetricsStore();
        config(['elastic_audit_metrics.enabled' => true, 'elastic_audit_metrics.batch_size' => 0]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('Metrics: batch_size must be an integer between 1 and 10000.')
            ->assertFailed();
    }

    public function test_a_metrics_store_makes_the_apm_checks_pass(): void
    {
        $this->useInMemoryMetricsStore();
        config([
            'http_logs.driver'                       => 'memory',
            'activity_logs.driver'                   => 'memory',
            'elastic_audit_metrics.enabled'          => true,
            'elastic_audit_metrics.profiles.enabled' => false,
        ]);

        $this->artisan('elastic-audit:health')
            ->doesntExpectOutputToContain('has no metrics store')
            ->assertSuccessful();
    }
}
