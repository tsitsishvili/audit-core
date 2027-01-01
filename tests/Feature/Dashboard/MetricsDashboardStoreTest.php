<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Dashboard;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\TraceSpanSource;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverview;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverviewBucket;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryMetricsStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryProfileStore;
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
            ->assertSee('Throughput and p95 latency')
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

    public function test_the_overview_leaves_latency_out_when_no_bucket_has_a_percentile(): void
    {
        $this->store->overview = $this->overviewWith(null, null);

        $this->get(route('elastic-audit-metrics.overview', [], false))
            ->assertOk()
            ->assertSee('id="metricsThroughputChart"', false)
            ->assertSee('data-export-name="Throughput"', false)
            ->assertDontSee('and p95 latency')
            ->assertDontSee('p95 ms')
            ->assertDontSee('latency: {', false);
    }

    public function test_the_overview_draws_latency_when_any_bucket_has_a_percentile(): void
    {
        $this->store->overview = $this->overviewWith(null, 321.0);

        $this->get(route('elastic-audit-metrics.overview', [], false))
            ->assertOk()
            ->assertSee('data-export-name="Throughput and p95 latency"', false)
            // A bucket without calls is drawn as 0, so an idle hour shows as one.
            ->assertSee("label: 'p95 ms', data: [0,321]", false)
            ->assertDontSee('spanGaps', false)
            ->assertSee('latency: {', false);
    }

    public function test_a_function_trend_without_percentiles_shows_calls(): void
    {
        $this->store->functionStatistics = [$this->functionRow(null, null)];

        $this->get(route('elastic-audit-metrics.functions', [], false))
            ->assertOk()
            ->assertSeeInOrder(['style="height: 9px"', 'style="height: 22px"'], false)
            ->assertSee('data-trend-metric="calls"', false)
            ->assertSee('data-trend-title="Calls"', false)
            ->assertSee('role="img" title="Calls per bucket" aria-label="Calls per bucket"', false)
            ->assertSee('breakdown by calls')
            ->assertSee('text: canvas.dataset.trendTitle', false)
            ->assertDontSee('data-trend-title="p75 ms"', false)
            ->assertDontSee('p75 per bucket')
            ->assertDontSee('breakdown by p75');
    }

    public function test_a_function_trend_with_percentiles_shows_p75(): void
    {
        $this->store->functionStatistics = [$this->functionRow(40.0, 10.0)];

        $this->get(route('elastic-audit-metrics.functions', [], false))
            ->assertOk()
            ->assertSeeInOrder(['style="height: 22px"', 'style="height: 6px"'], false)
            ->assertSee('data-trend-metric="p75"', false)
            ->assertSee('data-trend-title="p75 ms"', false)
            ->assertSee('role="img" title="p75 per bucket" aria-label="p75 per bucket"', false)
            ->assertSee('breakdown by p75')
            ->assertDontSee('data-trend-title="Calls"', false)
            ->assertDontSee('Calls per bucket')
            ->assertDontSee('breakdown by calls');
    }

    public function test_a_bucket_without_a_percentile_is_drawn_as_zero_in_a_p75_trend(): void
    {
        $this->store->functionStatistics = [$this->functionRow(null, 40.0)];

        $this->get(route('elastic-audit-metrics.functions', [], false))
            ->assertOk()
            ->assertSee('data-trend-metric="p75"', false)
            ->assertSeeInOrder(['style="height: 2px"', 'style="height: 22px"'], false)
            ->assertDontSee('<span class="w-1"></span>', false)
            ->assertSee('calls ? p.count : (p.p75_ms ?? 0)', false)
            ->assertDontSee('spanGaps', false)
            ->assertSee('breakdown by p75');
    }

    public function test_the_functions_heading_stays_as_it_was_without_a_trend(): void
    {
        $this->store->functionStatistics = [['trend' => []] + $this->functionRow(null, null)];

        $this->get(route('elastic-audit-metrics.functions', [], false))
            ->assertOk()
            ->assertSee('breakdown by p75')
            ->assertDontSee('breakdown by calls');
    }

    /** @return array<string, array{string}> */
    public static function performancePages(): array
    {
        return [
            'overview'     => ['overview'],
            'transactions' => ['transactions'],
            'functions'    => ['functions'],
        ];
    }

    #[DataProvider('performancePages')]
    public function test_a_failing_store_is_not_called_elasticsearch(string $page): void
    {
        $this->useDriver('database');
        $this->store->failure = new RuntimeException('unreachable');

        $this->get(route("elastic-audit-metrics.{$page}", [], false))
            ->assertOk()
            ->assertSee('Failed to query the audit log store.')
            ->assertDontSee('Elasticsearch');
    }

    #[DataProvider('performancePages')]
    public function test_a_failing_elasticsearch_store_is_named(string $page): void
    {
        $this->useDriver('elasticsearch');
        $this->store->failure = new RuntimeException('unreachable');

        $this->get(route("elastic-audit-metrics.{$page}", [], false))
            ->assertOk()
            ->assertSee('Failed to query Elasticsearch.');
    }

    public function test_the_profile_page_names_elasticsearch_only_when_it_is_the_storage(): void
    {
        $profiles = new InMemoryProfileStore;
        $profiles->write(LogDataFactory::profile(['profileId' => str_repeat('f', 32)]));

        foreach (['elasticsearch' => true, 'database' => false] as $driver => $named) {
            app(AuditStores::class)->extend(AuditStores::PROFILES, $driver, fn () => $profiles);
            config(['elastic_audit_metrics.driver' => $driver]);

            $response = $this->get(route('elastic-audit-metrics.profiles.show', str_repeat('f', 32), false))
                ->assertOk()
                ->assertSee('Source paths follow the');

            $named
                ? $response->assertSee('Not indexed by Elasticsearch.')
                : $response->assertDontSee('Elasticsearch');
        }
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

    private function useDriver(string $driver): void
    {
        app(AuditStores::class)->extend(AuditStores::METRICS, $driver, fn () => $this->store);
        config(['elastic_audit_metrics.driver' => $driver]);
    }

    private function overviewWith(?float ...$percentiles): MetricsOverview
    {
        $buckets = [];

        foreach ($percentiles as $hour => $p95) {
            $buckets[] = new MetricsOverviewBucket("2026-12-16T1{$hour}:00:00.000+04:00", 10, 0, $p95);
        }

        return new MetricsOverview(20, 0, 0, 88.0, 70.0, 321.0, 654.0, [], [], $buckets);
    }

    /** @return array<string, mixed> A function statistics row whose trend has 2 and then 5 calls. */
    private function functionRow(?float $first, ?float $second): array
    {
        return [
            'key'    => 'App\\Services\\Checkout::total', 'count' => 7, 'avg_ms' => 20.0, 'p75_ms' => 25.0,
            'p95_ms' => 30.0, 'max_ms' => 40.0, 'total_ms' => 140.0, 'self_ms' => 90.0, 'exact' => true,
            'status' => 'stable', 'delta_pct' => null, 'baseline_avg_ms' => null, 'baseline_count' => 0,
            'trend'  => [
                ['at' => '2026-12-16T10:00:00.000+04:00', 'p75_ms' => $first, 'count' => 2],
                ['at' => '2026-12-16T11:00:00.000+04:00', 'p75_ms' => $second, 'count' => 5],
            ],
        ];
    }
}
