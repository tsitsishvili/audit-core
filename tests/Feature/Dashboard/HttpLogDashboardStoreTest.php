<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Dashboard;

use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverviewBucket;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Feature\Concerns\ReadsDashboardPages;

class HttpLogDashboardStoreTest extends TestCase
{
    use ReadsDashboardPages;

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

    public function test_overview_renders_from_any_store(): void
    {
        $fake           = new InMemoryHttpLogStore;
        $fake->overview = new HttpLogOverview(
            total: 10,
            statusClasses: ['2xx' => 7, '5xx' => 3],
            successCount: 7,
            timeoutCount: 2,
            directions: ['outgoing' => 8, 'incoming' => 2],
            latencyAvgMs: 120.5,
            latencyP95Ms: 300.0,
            providers: [['provider' => 'stripe', 'count' => 6, 'latency_avg_ms' => 100.0]],
            buckets: [new HttpLogOverviewBucket('2026-12-16T10:00:00.000+04:00', 10, ['2xx' => 7, '5xx' => 3], 120.5, null)],
        );
        $this->useStore($fake);

        $this->get(route('http-logs.overview', [], false))
            ->assertOk()
            ->assertSee('70%')
            ->assertSee('stripe')
            ->assertSee('2026-12-16T10:00:00.000+04:00', false);
    }

    public function test_overview_breakdown_links_keep_the_time_window(): void
    {
        $fake           = new InMemoryHttpLogStore;
        $fake->overview = new HttpLogOverview(
            total: 10,
            statusClasses: ['2xx' => 7, '5xx' => 3],
            successCount: 7,
            timeoutCount: 2,
            directions: ['outgoing' => 8, 'incoming' => 2],
            latencyAvgMs: 120.5,
            latencyP95Ms: 300.0,
            providers: [['provider' => 'stripe', 'count' => 6, 'latency_avg_ms' => 100.0]],
            buckets: [new HttpLogOverviewBucket('2026-12-16T10:00:00.000+04:00', 10, ['2xx' => 7, '5xx' => 3], 120.5, null)],
        );
        $this->useStore($fake);

        $window   = ['from' => '2026-12-16T00:00', 'to' => '2026-12-17T00:00'];
        $response = $this->get(route('http-logs.overview', ['range' => 'custom'] + $window, false))->assertOk();
        $list     = route('http-logs.logs.index', [], false);

        $this->assertLinksTo($response, $list, $window + ['direction' => 'incoming']);
        $this->assertLinksTo($response, $list, $window + ['provider' => 'stripe']);
        $this->assertLinksTo($response, $list, $window + ['provider' => 'stripe', 'sort' => 'latency', 'dir' => 'desc']);
    }

    public function test_overview_breaks_the_events_down_by_source(): void
    {
        $this->useStore($this->storeWithSources(['api:http' => 7, 'api:queue' => 3]));

        $window   = ['from' => '2026-12-16T00:00', 'to' => '2026-12-17T00:00'];
        $response = $this->get(route('http-logs.overview', ['range' => 'custom'] + $window, false))->assertOk();

        $response->assertSeeInOrder(['Top sources', 'app & runtime', 'api:http', 'api:queue']);
        $this->assertLinksTo($response, route('http-logs.logs.index', [], false), $window + ['source' => 'api:queue']);
    }

    public function test_overview_says_so_when_the_store_counts_no_sources(): void
    {
        $this->useStore($this->storeWithSources());

        $this->get(route('http-logs.overview', [], false))
            ->assertOk()
            ->assertSee('No source data yet.');
    }

    public function test_latency_chart_leaves_out_the_p95_line_when_no_bucket_has_one(): void
    {
        $this->useStore($this->storeWithBucketP95(null, null));

        $this->get(route('http-logs.overview', ['range' => '24h'], false))
            ->assertOk()
            ->assertSee('Avg · per hour')
            ->assertDontSee('Avg & p95')
            ->assertDontSee("label: 'p95'", false);
    }

    public function test_latency_chart_keeps_the_p95_line_when_a_bucket_has_one(): void
    {
        $this->useStore($this->storeWithBucketP95(null, 310.0));

        $this->get(route('http-logs.overview', ['range' => '24h'], false))
            ->assertOk()
            ->assertSee('Avg & p95 · per hour')
            ->assertSee("{ label: 'p95', data: [null,310]", false);
    }

    public function test_overview_shows_the_neutral_error(): void
    {
        $store = $this->createStub(HttpLogStore::class);
        $store->method('overview')->willThrowException(new RuntimeException('boom at elastic.internal'));
        $this->useStore($store);

        $this->get(route('http-logs.overview', [], false))
            ->assertOk()
            ->assertSee('Failed to query the audit log store. Check the application log for details.')
            ->assertDontSee('elastic.internal');
    }

    public function test_overview_ignores_an_array_valued_window(): void
    {
        $this->useStore(new InMemoryHttpLogStore);

        $this->get(route('http-logs.overview', ['range' => 'custom', 'from' => ['x'], 'to' => ['y']], false))
            ->assertOk()
            ->assertDontSee('Storage error');
    }

    public function test_log_rows_open_the_detail_page_through_data_href(): void
    {
        $store = new InMemoryHttpLogStore;
        $store->write(LogDataFactory::http(['eventId' => 'evt-1']));
        $this->useStore($store);

        $this->get(route('http-logs.logs.index', [], false))
            ->assertOk()
            ->assertSee('data-href="'.route('http-logs.logs.show', 'evt-1', false).'"', false)
            ->assertDontSee('onclick="window.location', false)
            ->assertDontSee('event.stopPropagation', false);
    }

    public function test_list_passes_the_source_filters_to_the_store(): void
    {
        $store = $this->createMock(HttpLogStore::class);
        $store->expects($this->once())
            ->method('search')
            ->with($this->callback(fn (array $filters): bool => ($filters['source'] ?? null) === 'api:queue'
                && ($filters['source_app'] ?? null) === 'api'
                && ($filters['source_runtime'] ?? null) === 'queue'))
            ->willReturn(['hits' => [], 'total' => 0]);
        $store->method('filterOptions')->willReturn($this->filterOptions());
        $this->useStore($store);

        $query = ['source' => 'api:queue', 'source_app' => 'api', 'source_runtime' => 'queue'];

        $this->get(route('http-logs.logs.index', $query, false))->assertOk();
    }

    public function test_list_offers_the_sources_and_keeps_an_unlisted_one_selected(): void
    {
        $store = $this->createStub(HttpLogStore::class);
        $store->method('search')->willReturn(['hits' => [], 'total' => 0]);
        $store->method('filterOptions')->willReturn($this->filterOptions([
            'source_names'    => ['api:http'],
            'source_apps'     => ['api'],
            'source_runtimes' => ['http', 'queue'],
        ]));
        $this->useStore($store);

        $this->get(route('http-logs.logs.index', ['source' => 'admin:queue'], false))
            ->assertOk()
            ->assertSee('<option value="api:http"', false)
            ->assertSee('<option value="admin:queue" selected', false)
            ->assertSee('name="source_app"', false)
            ->assertSee('<option value="api"', false)
            ->assertSee('name="source_runtime"', false)
            ->assertSee('<option value="queue"', false);
    }

    public function test_list_renders_for_a_store_that_lists_no_sources(): void
    {
        $sources = ['source_names' => true, 'source_apps' => true, 'source_runtimes' => true];
        $seeded  = new InMemoryHttpLogStore;
        $seeded->write(LogDataFactory::http([
            'source' => LogDataFactory::source(sourceApp: 'api', sourceRuntime: 'queue'),
        ]));

        $store = $this->createStub(HttpLogStore::class);
        $store->method('search')->willReturn($seeded->search([], 1, 25));
        $store->method('filterOptions')->willReturn(array_diff_key($this->filterOptions(['services' => ['orders-api']]), $sources));
        $this->useStore($store);

        $list     = route('http-logs.logs.index', [], false);
        $response = $this->get($list)
            ->assertOk()
            ->assertDontSee('Storage error')
            ->assertSee('<option value="orders-api"', false)
            ->assertSee('api:queue')
            ->assertDontSee('name="source"', false)
            ->assertDontSee('name="source_app"', false)
            ->assertDontSee('name="source_runtime"', false);

        $this->assertSame([], $this->linkQueriesWith($response, $list, 'source'));
    }

    public function test_list_keeps_the_source_filters_when_the_store_cannot_be_read(): void
    {
        $store = $this->createStub(HttpLogStore::class);
        $store->method('search')->willThrowException(new RuntimeException('down'));
        $this->useStore($store);

        $this->get(route('http-logs.logs.index', ['source' => 'api:queue'], false))
            ->assertOk()
            ->assertSee('name="source"', false)
            ->assertSee('<option value="api:queue"', false);
    }

    public function test_list_rows_show_the_source_and_filter_by_it(): void
    {
        $store = new InMemoryHttpLogStore;
        $store->write(LogDataFactory::http([
            'eventId' => 'evt-1',
            'source'  => LogDataFactory::source(sourceApp: 'api', sourceRuntime: 'queue'),
        ]));
        $this->useStore($store);

        $response = $this->get(route('http-logs.logs.index', [], false))->assertOk()->assertSee('api:queue');
        $list     = route('http-logs.logs.index', [], false);
        $paging   = ['per_page' => '25', 'sort' => 'time', 'dir' => 'desc'];

        $this->assertLinksTo($response, $list, $paging + ['source' => 'api:queue']);
    }

    public function test_detail_shows_the_source_and_links_it(): void
    {
        $store = new InMemoryHttpLogStore;
        $store->write(LogDataFactory::http([
            'eventId' => 'evt-1',
            'source'  => LogDataFactory::source(sourceApp: 'api', sourceRuntime: 'queue'),
        ]));
        $this->useStore($store);

        $response = $this->get(route('http-logs.logs.show', 'evt-1', false))
            ->assertOk()
            ->assertSeeInOrder(['Source', 'api:queue', 'Source app', 'api', 'Source runtime', 'queue']);

        $this->assertLinksTo($response, route('http-logs.logs.index', [], false), ['source' => 'api:queue']);
    }

    public function test_detail_lets_the_trace_id_wrap(): void
    {
        $traceId = str_repeat('a', 32);
        $store   = new InMemoryHttpLogStore;
        $store->write(LogDataFactory::http(['eventId' => 'evt-1', 'traceId' => $traceId]));
        $this->useStore($store);

        $trace = preg_quote(route('elastic-audit-metrics.traces.show', $traceId, false), '/');
        $html  = (string) $this->get(route('http-logs.logs.show', 'evt-1', false))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<a href="'.$trace.'"\s+class="([^"]*)"/', $html, $link));
        $this->assertStringNotContainsString('whitespace-nowrap', $link[1]);
    }

    public function test_an_entry_written_before_the_source_fields_renders_without_one(): void
    {
        $store = new InMemoryHttpLogStore;
        $store->write(LogDataFactory::http(['eventId' => 'evt-old']));
        unset($store->records['evt-old']['source']);
        $this->useStore($store);

        $list     = route('http-logs.logs.index', [], false);
        $response = $this->get($list)->assertOk()->assertSee('orders-api');
        $this->assertSame([], $this->linkQueriesWith($response, $list, 'source'));

        $response = $this->get(route('http-logs.logs.show', 'evt-old', false))
            ->assertOk()
            ->assertSeeInOrder(['Source', '—', 'Source app', '—', 'Source runtime', '—']);
        $this->assertSame([], $this->linkQueriesWith($response, $list, 'source'));
    }

    /**
     * Every list the store returns, empty unless overridden.
     *
     * @param  array<string, list<string>>  $overrides
     * @return array<string, list<string>>
     */
    private function filterOptions(array $overrides = []): array
    {
        return $overrides + [
            'providers'       => [],
            'event_types'     => [],
            'services'        => [],
            'executions'      => [],
            'source_names'    => [],
            'source_apps'     => [],
            'source_runtimes' => [],
        ];
    }

    private function storeWithBucketP95(?float $first, ?float $second): InMemoryHttpLogStore
    {
        $store           = new InMemoryHttpLogStore;
        $store->overview = new HttpLogOverview(
            total: 4,
            statusClasses: ['2xx' => 4],
            successCount: 4,
            timeoutCount: 0,
            directions: ['outgoing' => 4],
            latencyAvgMs: 150.0,
            latencyP95Ms: 300.0,
            providers: [],
            buckets: [
                new HttpLogOverviewBucket('2026-12-16T10:00:00.000+00:00', 2, ['2xx' => 2], 140.0, $first),
                new HttpLogOverviewBucket('2026-12-16T11:00:00.000+00:00', 2, ['2xx' => 2], 160.0, $second),
            ],
        );

        return $store;
    }

    /**
     * @param  array<string, int>  $sources
     */
    private function storeWithSources(array $sources = []): InMemoryHttpLogStore
    {
        $store           = new InMemoryHttpLogStore;
        $store->overview = new HttpLogOverview(
            total: 10,
            statusClasses: ['2xx' => 10],
            successCount: 10,
            timeoutCount: 0,
            directions: ['outgoing' => 10],
            latencyAvgMs: null,
            latencyP95Ms: null,
            providers: [],
            buckets: [],
            sources: $sources,
        );

        return $store;
    }

    private function useStore(HttpLogStore $store): void
    {
        app(AuditStores::class)->extend(AuditStores::HTTP, 'memory', fn () => $store);
        config(['http_logs.driver' => 'memory']);
    }
}
