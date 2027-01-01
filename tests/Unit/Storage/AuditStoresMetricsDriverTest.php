<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Storage;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\Apm;
use Tsitsishvili\ElasticAudit\Testing\InMemoryMetricsStore;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class AuditStoresMetricsDriverTest extends TestCase
{
    #[DataProvider('cases')]
    public function test_the_metrics_driver_follows_the_logs(
        ?string $explicit, string $activity, string $http, array $logStores, array $metricsStores, string $expected,
    ): void {
        config(['elastic_audit_metrics.driver' => $explicit, 'activity_logs.driver' => $activity, 'http_logs.driver' => $http]);

        $stores = new AuditStores($this->app);

        // driver() only asks whether a factory exists; none of these is ever called.
        foreach ($logStores as [$subsystem, $driver]) {
            $stores->extend($subsystem, $driver, static fn () => throw new LogicException('not resolved'));
        }

        foreach ($metricsStores as $driver) {
            $stores->extend(AuditStores::METRICS, $driver, static fn () => new InMemoryMetricsStore);
        }

        $this->assertSame($expected, $stores->driver(AuditStores::METRICS));
        $this->assertSame($expected, $stores->driver(AuditStores::PROFILES));
    }

    public static function cases(): array
    {
        [$a, $h] = [AuditStores::ACTIVITY, AuditStores::HTTP];

        return [
            'explicit wins'                       => ['file', 'database', 'database', [[$a, 'database']], ['database', 'file'], 'file'],
            'explicit wins without a store'       => ['memory', 'database', 'database', [[$a, 'database']], ['database'], 'memory'],
            'an empty string is unset'            => ['', 'file', 'file', [[$a, 'file']], ['file'], 'file'],
            'follows the activity logs first'     => [null, 'database', 'elasticsearch', [[$a, 'database'], [$h, 'elasticsearch']], ['database', 'elasticsearch'], 'database'],
            'then the HTTP logs'                  => [null, 'memory', 'file', [[$a, 'memory'], [$h, 'file']], ['file'], 'file'],
            'an uninstalled log is not a choice'  => [null, 'elasticsearch', 'database', [[$h, 'database']], ['database', 'elasticsearch'], 'database'],
            'old log driver, Elasticsearch there' => [null, 'database', 'database', [[$a, 'database'], [$h, 'database']], ['elasticsearch'], 'elasticsearch'],
            'old log driver alone'                => [null, 'database', 'database', [[$a, 'database']], [], 'database'],
            'nothing installed'                   => [null, 'elasticsearch', 'elasticsearch', [], [], 'elasticsearch'],
        ];
    }

    public function test_apm_is_off_when_the_logs_driver_has_no_metrics_store(): void
    {
        config(['elastic_audit_metrics.enabled' => true, 'activity_logs.driver' => 'database']);

        $stores = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::ACTIVITY, 'database', static fn () => throw new LogicException('not resolved'));

        $this->assertSame('database', $stores->driver(AuditStores::METRICS));
        $this->assertFalse(Apm::available());
    }
}
