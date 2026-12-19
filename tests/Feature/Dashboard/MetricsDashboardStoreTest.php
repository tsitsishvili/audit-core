<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Dashboard;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverview;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverviewBucket;
use Tsitsishvili\ElasticAudit\Testing\InMemoryMetricsStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

/** The Performance dashboard renders whatever the registered metrics store returns. */
class MetricsDashboardStoreTest extends TestCase
{
    private InMemoryMetricsStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        Dashboard::auth(fn () => true);
    }

    protected function tearDown(): void
    {
        Dashboard::auth(null);

        parent::tearDown();
    }

    public function test_the_overview_shows_the_store_overview(): void
    {
        $this->store->overview = new MetricsOverview(
            total: 1234,
            failures: 56,
            profiled: 7,
            averageMs: 88.0,
            p50Ms: 70.0,
            p95Ms: 321.0,
            p99Ms: 654.0,
            byType: [['key' => 'request', 'count' => 1000], ['key' => 'job', 'count' => 234]],
            slowest: [['key' => 'GET /slow', 'avg_ms' => 900.0]],
            buckets: [new MetricsOverviewBucket('2026-12-16T10:00:00.000+04:00', 1234, 56, 321.0)],
        );

        $this->get(route('elastic-audit-metrics.overview', [], false))
            ->assertOk()
            ->assertSee('1,234')
            ->assertSee('56')
            ->assertSee('321 ms')
            ->assertSee('request')
            ->assertSee('GET /slow')
            ->assertSee('2026-12-16T10:00:00.000+04:00', false);
    }

    public function test_the_overview_renders_an_empty_store(): void
    {
        $this->get(route('elastic-audit-metrics.overview', [], false))
            ->assertOk()
            ->assertSee('No transactions for this window.')
            ->assertSee('No transactions in this window.');
    }

    #[DefineEnvironment('useDatabaseDriver')]
    public function test_without_a_metrics_store_the_performance_routes_do_not_exist(): void
    {
        $this->assertFalse(Route::has('elastic-audit-metrics.overview'));
        $this->assertFalse(Route::has('elastic-audit-metrics.find'));
        $this->assertFalse($this->app->bound(TraceSpanSource::class));
    }

    public function test_the_trace_span_source_reads_the_metrics_store(): void
    {
        $traceId = str_repeat('a', 32);
        $this->store->writeMany([LogDataFactory::metric(['traceId' => $traceId, 'eventId' => 'm1'])]);

        $result = $this->app->make(TraceSpanSource::class)->forTrace($traceId);

        $this->assertSame(1, $result['total']);
        $this->assertSame('m1', $result['hits'][0]['_id']);
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('elastic_audit_metrics.enabled', true);

        // Environment attributes run first: a test that picked the driver keeps it, and so gets no store.
        if ($app['config']->get('elastic_audit_metrics.driver') === 'database') {
            return;
        }

        $app['config']->set('elastic_audit_metrics.driver', 'memory');
        $this->store = $this->useInMemoryMetricsStore($app);
    }

    protected function useDatabaseDriver($app): void
    {
        $app['config']->set('elastic_audit_metrics.enabled', true);
        $app['config']->set('elastic_audit_metrics.driver', 'database');
    }
}
