<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tsitsishvili\ElasticAudit\Console\ElasticAuditHealthCommand;
use Tsitsishvili\ElasticAudit\Contracts\HealthCheck;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\HealthReport;
use Tsitsishvili\ElasticAudit\Support\QueuedSubsystemHealth;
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
            .'Install tsitsishvili/audit-database or set ELASTIC_AUDIT_METRICS_DRIVER.';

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

    public function test_an_installed_driver_without_a_metrics_store_is_asked_to_update_its_package(): void
    {
        $this->app->make(AuditStores::class)
            ->extend(AuditStores::ACTIVITY, 'database', fn () => new InMemoryActivityLogStore);
        config([
            'http_logs.enabled'             => false,
            'activity_logs.driver'          => 'database',
            'elastic_audit_metrics.enabled' => true,
        ]);

        [$status, $messages] = $this->healthChecks();

        $this->assertSame(1, $status);
        $this->assertContains(
            'Performance monitoring is enabled, but the [database] driver has no metrics store: '
            .'update tsitsishvili/audit-database to a version that stores performance data.',
            $messages,
        );
        $this->assertStringNotContainsString('elastic-audit', implode("\n", $messages));
    }

    public function test_a_driver_that_is_not_installed_is_asked_for_by_its_package_alone(): void
    {
        config(['elastic_audit_metrics.enabled' => true, 'elastic_audit_metrics.driver' => 'elasticsearch']);

        [$status, $messages] = $this->healthChecks();

        $this->assertSame(1, $status);
        $this->assertContains(
            'Performance monitoring is enabled, but the [elasticsearch] driver has no metrics store. '
            .'Install tsitsishvili/elastic-audit or set ELASTIC_AUDIT_METRICS_DRIVER.',
            $messages,
        );
        $this->assertStringNotContainsString('tsitsishvili/audit-', implode("\n", $messages));
    }

    public function test_a_driver_outside_the_catalog_is_offered_every_storage_package(): void
    {
        config(['elastic_audit_metrics.enabled' => true, 'elastic_audit_metrics.driver' => 'memory']);

        [$status, $messages] = $this->healthChecks();

        $this->assertSame(1, $status);
        $this->assertContains(
            'Performance monitoring is enabled, but the [memory] driver has no metrics store. '
            .'Set ELASTIC_AUDIT_METRICS_DRIVER to the driver of an installed storage package: '
            .'tsitsishvili/elastic-audit (elasticsearch), tsitsishvili/audit-database (database), '
            .'tsitsishvili/audit-file (file).',
            $messages,
        );
    }

    public function test_core_checks_the_queues_of_a_driver_other_than_elasticsearch(): void
    {
        config(['elastic_audit_metrics.enabled' => true, 'elastic_audit_metrics.driver' => 'memory']);
        $this->useInMemoryMetricsStore();

        [, $messages] = $this->healthChecks();

        $this->assertContains('Metrics: queue=default.', $messages);
        $this->assertContains('Metrics: retention_days=30.', $messages);
        $this->assertContains('Profiles: queue=default.', $messages);
        $this->assertContains('Profiles: retention_days=7.', $messages);

        config(['elastic_audit_metrics.queue' => '']);
        [$status, $messages] = $this->healthChecks();

        $this->assertSame(1, $status);
        $this->assertContains('Metrics: queue name is empty.', $messages);
    }

    public function test_the_profiles_queue_is_not_checked_when_profiles_are_disabled(): void
    {
        config([
            'elastic_audit_metrics.enabled'          => true,
            'elastic_audit_metrics.driver'           => 'memory',
            'elastic_audit_metrics.profiles.enabled' => false,
        ]);
        $this->useInMemoryMetricsStore();

        [, $messages] = $this->healthChecks();

        $this->assertContains('Metrics: queue=default.', $messages);
        $this->assertNotContains('Profiles: queue=default.', $messages);
    }

    public function test_core_leaves_the_elasticsearch_queues_to_its_health_check(): void
    {
        config(['elastic_audit_metrics.enabled' => true, 'elastic_audit_metrics.driver' => 'elasticsearch']);
        $this->useInMemoryMetricsStore();

        [, $messages] = $this->healthChecks();

        $this->assertStringNotContainsString('Metrics: queue=', implode("\n", $messages));
        $this->assertStringNotContainsString('Profiles: queue=', implode("\n", $messages));
    }

    public function test_a_queue_line_a_driver_check_repeats_is_printed_once(): void
    {
        config(['elastic_audit_metrics.enabled' => true, 'elastic_audit_metrics.driver' => 'memory']);
        $this->useInMemoryMetricsStore();

        // Stands in for a storage driver that also checks the queue under --all.
        $this->app->instance('tests.queue-health', new class implements HealthCheck
        {
            public function run(HealthReport $report, bool $all): void
            {
                QueuedSubsystemHealth::check($report, 'Metrics', 'elastic_audit_metrics', 'default');
            }
        });
        $this->app->tag(['tests.queue-health'], 'elastic-audit.health-checks');

        Artisan::call('elastic-audit:health', ['--all' => true]);

        $this->assertSame(1, substr_count(Artisan::output(), 'Metrics: queue=default.'));
    }

    /** @return array{int, list<string>} the exit code and the reported messages */
    private function healthChecks(): array
    {
        $status = Artisan::call('elastic-audit:health', ['--json' => true]);

        return [$status, array_column(json_decode(Artisan::output(), true)['checks'], 'message')];
    }
}
