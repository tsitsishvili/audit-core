<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Dashboard;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverview;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverviewBucket;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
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
    public function test_without_a_metrics_store_only_the_performance_routes_are_missing(): void
    {
        foreach (['overview', 'transactions', 'functions', 'profiles.show'] as $name) {
            $this->assertFalse(Route::has("elastic-audit-metrics.{$name}"), $name);
        }

        $this->assertTrue(Route::has('elastic-audit-metrics.find'));
        $this->assertTrue(Route::has('elastic-audit-metrics.traces.show'));
        $this->assertFalse($this->app->bound(TraceSpanSource::class));
    }

    #[DefineEnvironment('useDatabaseDriver')]
    public function test_without_a_metrics_store_the_trace_page_shows_http_rows_and_a_notice(): void
    {
        $traceId = str_repeat('c', 32);
        $http    = new InMemoryHttpLogStore;
        $http->write(LogDataFactory::http(['eventId' => 'evt-no-apm', 'traceId' => $traceId]));
        app(AuditStores::class)->extend(AuditStores::HTTP, 'memory', fn () => $http);
        config(['http_logs.driver' => 'memory', 'http_logs.dashboard.enabled' => true, 'activity_logs.dashboard.enabled' => false]);

        $this->get(route('elastic-audit-metrics.traces.show', $traceId, false))
            ->assertOk()
            ->assertSee('/orders')
            ->assertSee('performance monitoring is not available', false);

        $this->get(route('elastic-audit-metrics.traces.show', str_repeat('d', 32), false))->assertNotFound();
    }

    #[DefineEnvironment('useDatabaseDriver')]
    public function test_without_a_metrics_store_the_id_search_resolves_an_http_event_id(): void
    {
        $traceId = str_repeat('e', 32);
        $http    = new InMemoryHttpLogStore;
        $http->write(LogDataFactory::http(['eventId' => 'evt-search', 'requestId' => 'req-search', 'traceId' => $traceId]));
        app(AuditStores::class)->extend(AuditStores::HTTP, 'memory', fn () => $http);
        config(['http_logs.driver' => 'memory', 'http_logs.dashboard.enabled' => true]);

        $this->get(route('elastic-audit-metrics.find', ['id' => 'evt-search'], false))
            ->assertRedirect(route('elastic-audit-metrics.traces.show', $traceId));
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
