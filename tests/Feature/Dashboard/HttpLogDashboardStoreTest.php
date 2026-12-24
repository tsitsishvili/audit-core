<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Dashboard;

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
        $store->method('overview')->willThrowException(new \RuntimeException('boom at elastic.internal'));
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

    private function useStore(HttpLogStore $store): void
    {
        app(AuditStores::class)->extend(AuditStores::HTTP, 'memory', fn () => $store);
        config(['http_logs.driver' => 'memory']);
    }
}
