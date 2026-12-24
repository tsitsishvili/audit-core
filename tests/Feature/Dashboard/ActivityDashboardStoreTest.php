<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Dashboard;

use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverview;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverviewBucket;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Feature\Concerns\ReadsDashboardPages;

class ActivityDashboardStoreTest extends TestCase
{
    use ReadsDashboardPages;

    /** A custom window, so the links built from it can be written out by hand. */
    private const WINDOW = ['from' => '2026-12-16T00:00', 'to' => '2026-12-17T00:00'];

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
        $fake           = new InMemoryActivityLogStore;
        $fake->overview = new ActivityLogOverview(
            total: 10,
            successCount: 8,
            failureCount: 2,
            actions: [['action' => 'order.created', 'count' => 6], ['action' => 'user.login', 'count' => 4]],
            distinctActions: 2,
            actorTypes: ['user' => 9, 'system' => 1],
            buckets: [new ActivityLogOverviewBucket('2026-12-16T10:00:00.000+04:00', 8, 2)],
        );
        $this->useStore($fake);

        $this->get(route('activity-logs.overview', [], false))
            ->assertOk()
            ->assertSee('80%')
            ->assertSee('order.created')
            ->assertSee('system')
            ->assertSee('2026-12-16T10:00:00.000+04:00', false);
    }

    public function test_overview_shows_the_neutral_error(): void
    {
        $store = $this->createStub(ActivityLogStore::class);
        $store->method('overview')->willThrowException(new RuntimeException('boom at elastic.internal'));
        $this->useStore($store);

        $this->get(route('activity-logs.overview', [], false))
            ->assertOk()
            ->assertSee('Failed to query the audit log store. Check the application log for details.')
            ->assertDontSee('elastic.internal');
    }

    public function test_overview_ignores_an_array_valued_window(): void
    {
        $this->useStore(new InMemoryActivityLogStore);

        $this->get(route('activity-logs.overview', ['range' => 'custom', 'from' => ['x'], 'to' => ['y']], false))
            ->assertOk()
            ->assertDontSee('Storage error');
    }

    public function test_list_rows_open_the_detail_page_through_data_href(): void
    {
        $store = new InMemoryActivityLogStore;
        $store->write(LogDataFactory::activity(['eventId' => 'evt-1']));
        $this->useStore($store);

        $this->get(route('activity-logs.logs.index', [], false))
            ->assertOk()
            ->assertSee('data-href="'.route('activity-logs.logs.show', 'evt-1', false).'"', false)
            ->assertDontSee('onclick="window.location', false)
            ->assertDontSee('event.stopPropagation', false);
    }

    public function test_overview_highlights_the_top_action_and_links_to_it(): void
    {
        $this->useStore($this->storeWithOverview());

        $card = $this->statCard($this->getOverview(), 'Top action');

        $this->assertSame('6', $card['value']);
        $this->assertStringContainsString('order.created', $card['sub']);
        $this->assertEquals(self::WINDOW + ['action' => 'order.created'], $card['query']);
    }

    public function test_overview_top_action_card_says_so_when_there_are_no_events(): void
    {
        $this->useStore(new InMemoryActivityLogStore);

        $card = $this->statCard($this->getOverview(), 'Top action');

        $this->assertSame('—', $card['value']);
        $this->assertStringContainsString('no events', $card['sub']);
    }

    public function test_overview_still_counts_the_distinct_actions(): void
    {
        $this->useStore($this->storeWithOverview());

        $this->getOverview()->assertSee('37 distinct');
    }

    public function test_overview_breakdown_rows_show_their_share_of_the_events(): void
    {
        $this->useStore($this->storeWithOverview());

        // 6 of 10 events are order.created; 9 of 10 actors are users.
        $this->getOverview()->assertSee('60%')->assertSee('90%');
    }

    public function test_overview_breakdown_links_keep_the_time_window(): void
    {
        $this->useStore($this->storeWithOverview());

        $response = $this->getOverview();
        $list     = route('activity-logs.logs.index', [], false);

        $this->assertLinksTo($response, $list, self::WINDOW + ['action' => 'user.login']);
        $this->assertLinksTo($response, $list, self::WINDOW + ['actor_type' => 'system']);
    }

    public function test_overview_breaks_the_events_down_by_source(): void
    {
        $this->useStore($this->storeWithOverview(['api:http' => 7, 'api:queue' => 3]));

        $response = $this->getOverview();

        $response->assertSeeInOrder(['By actor type', 'By source', 'api:http', '70%', 'api:queue', '30%']);
        $this->assertLinksTo($response, route('activity-logs.logs.index', [], false), self::WINDOW + ['source' => 'api:queue']);
    }

    public function test_overview_says_so_when_the_store_counts_no_sources(): void
    {
        $this->useStore($this->storeWithOverview());

        $this->getOverview()->assertSee('No source data yet.');
    }

    public function test_list_offers_the_entity_types_as_a_filter(): void
    {
        $store = $this->createStub(ActivityLogStore::class);
        $store->method('search')->willReturn(['hits' => [], 'total' => 0]);
        $store->method('filterOptions')->willReturn([
            'actions'      => [],
            'actor_types'  => [],
            'entity_types' => ['invoice', 'order'],
            'services'     => [],
            'executions'   => [],
        ]);
        $this->useStore($store);

        $this->get(route('activity-logs.logs.index', ['entity_type' => 'order'], false))
            ->assertOk()
            ->assertSee('<option value="invoice"', false)
            ->assertSee('<option value="order" selected', false)
            // One field per filter: a hidden copy would send the old value next to the chosen one.
            ->assertDontSee('type="hidden" name="entity_type"', false);
    }

    public function test_list_links_each_actor_and_entity_to_its_history(): void
    {
        $store = new InMemoryActivityLogStore;
        $store->write(LogDataFactory::activity(['eventId' => 'evt-1']));
        $this->useStore($store);

        $response = $this->get(route('activity-logs.logs.index', [], false))->assertOk();
        $list     = route('activity-logs.logs.index', [], false);
        $paging   = ['per_page' => '25', 'sort' => 'time', 'dir' => 'desc'];

        $this->assertLinksTo($response, $list, $paging + ['actor_type' => 'user', 'actor_id' => '42']);
        $this->assertLinksTo($response, $list, $paging + ['entity_type' => 'order', 'entity_id' => '7']);
    }

    public function test_list_action_is_a_link_to_the_detail_page(): void
    {
        $store = new InMemoryActivityLogStore;
        $store->write(LogDataFactory::activity(['eventId' => 'evt-1']));
        $this->useStore($store);

        $response = $this->get(route('activity-logs.logs.index', [], false))->assertOk();

        $this->assertLinksTo($response, route('activity-logs.logs.show', 'evt-1', false));
    }

    public function test_detail_leads_with_the_entity_and_names_the_actor(): void
    {
        $this->getDetail()->assertSeeInOrder(['order #7', 'order.updated', 'by', 'user', '#42', 'Changes']);
    }

    public function test_detail_links_to_the_activity_that_shares_its_details(): void
    {
        $response = $this->getDetail();
        $list     = route('activity-logs.logs.index', [], false);

        $this->assertLinksTo($response, $list, ['actor_type' => 'user', 'actor_id' => '42']);
        $this->assertLinksTo($response, $list, ['entity_type' => 'order', 'entity_id' => '7']);
        $this->assertLinksTo($response, $list, ['service' => 'orders-api']);
        $this->assertLinksTo($response, $list, ['execution_name' => 'orders.store']);
        $this->assertLinksTo($response, $list, ['request_id' => 'req-123']);
    }

    public function test_detail_shows_the_event_id(): void
    {
        $this->getDetail(['eventId' => 'evt-shown-on-the-page'])->assertSee('evt-shown-on-the-page');
    }

    public function test_detail_counts_the_changed_fields(): void
    {
        $this->getDetail(['changes' => [
            'status' => ['old' => 'pending', 'new' => 'paid'],
            'total'  => ['old' => 10, 'new' => 12],
        ]])->assertSee('2 fields');
    }

    public function test_detail_says_when_a_change_has_no_recorded_previous_value(): void
    {
        // Events written before changes carried {old, new} hold the new value alone.
        $this->getDetail(['changes' => ['status' => 'paid']])
            ->assertSee('Previous value not recorded')
            ->assertSee('paid');
    }

    public function test_list_passes_the_source_filters_to_the_store(): void
    {
        $store = $this->createMock(ActivityLogStore::class);
        $store->expects($this->once())
            ->method('search')
            ->with($this->callback(fn (array $filters): bool => ($filters['source'] ?? null) === 'api:queue'
                && ($filters['source_app'] ?? null) === 'api'
                && ($filters['source_runtime'] ?? null) === 'queue'))
            ->willReturn(['hits' => [], 'total' => 0]);
        $store->method('filterOptions')->willReturn($this->filterOptions());
        $this->useStore($store);

        $query = ['source' => 'api:queue', 'source_app' => 'api', 'source_runtime' => 'queue'];

        $this->get(route('activity-logs.logs.index', $query, false))->assertOk();
    }

    public function test_list_offers_the_sources_and_keeps_an_unlisted_one_selected(): void
    {
        $store = $this->createStub(ActivityLogStore::class);
        $store->method('search')->willReturn(['hits' => [], 'total' => 0]);
        $store->method('filterOptions')->willReturn($this->filterOptions([
            'source_names'    => ['api:http'],
            'source_apps'     => ['api'],
            'source_runtimes' => ['http', 'queue'],
        ]));
        $this->useStore($store);

        $this->get(route('activity-logs.logs.index', ['source' => 'admin:queue'], false))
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
        $seeded  = new InMemoryActivityLogStore;
        $seeded->write(LogDataFactory::activity([
            'source' => LogDataFactory::source(sourceApp: 'api', sourceRuntime: 'queue'),
        ]));

        $store = $this->createStub(ActivityLogStore::class);
        $store->method('search')->willReturn($seeded->search([], 1, 25));
        $store->method('filterOptions')->willReturn(array_diff_key($this->filterOptions(['services' => ['orders-api']]), $sources));
        $this->useStore($store);

        $list     = route('activity-logs.logs.index', [], false);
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
        $store = $this->createStub(ActivityLogStore::class);
        $store->method('search')->willThrowException(new RuntimeException('down'));
        $this->useStore($store);

        $this->get(route('activity-logs.logs.index', ['source' => 'api:queue'], false))
            ->assertOk()
            ->assertSee('name="source"', false)
            ->assertSee('<option value="api:queue"', false);
    }

    public function test_list_rows_show_the_source_and_filter_by_it(): void
    {
        $store = new InMemoryActivityLogStore;
        $store->write(LogDataFactory::activity([
            'eventId' => 'evt-1',
            'source'  => LogDataFactory::source(sourceApp: 'api', sourceRuntime: 'queue'),
        ]));
        $this->useStore($store);

        $response = $this->get(route('activity-logs.logs.index', [], false))->assertOk()->assertSee('api:queue');
        $list     = route('activity-logs.logs.index', [], false);
        $paging   = ['per_page' => '25', 'sort' => 'time', 'dir' => 'desc'];

        $this->assertLinksTo($response, $list, $paging + ['source' => 'api:queue']);
    }

    public function test_detail_shows_the_source_and_links_it(): void
    {
        $store = new InMemoryActivityLogStore;
        $store->write(LogDataFactory::activity([
            'eventId' => 'evt-1',
            'source'  => LogDataFactory::source(sourceApp: 'api', sourceRuntime: 'queue'),
        ]));
        $this->useStore($store);

        $response = $this->get(route('activity-logs.logs.show', 'evt-1', false))
            ->assertOk()
            ->assertSeeInOrder(['Source', 'api:queue', 'Source app', 'api', 'Source runtime', 'queue'])
            // The header chip names the source in place of the application and execution type.
            ->assertDontSee('orders-api · http');

        $this->assertLinksTo($response, route('activity-logs.logs.index', [], false), ['source' => 'api:queue']);
    }

    public function test_detail_lets_the_trace_id_wrap(): void
    {
        $traceId = str_repeat('a', 32);
        $store   = new InMemoryActivityLogStore;
        $store->write(LogDataFactory::activity(['eventId' => 'evt-1', 'traceId' => $traceId]));
        $this->useStore($store);

        $trace = preg_quote(route('elastic-audit-metrics.traces.show', $traceId, false), '/');
        $html  = (string) $this->get(route('activity-logs.logs.show', 'evt-1', false))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<a href="'.$trace.'"\s+class="([^"]*)"/', $html, $link));
        $this->assertStringNotContainsString('whitespace-nowrap', $link[1]);
    }

    public function test_an_entry_written_before_the_source_fields_renders_without_one(): void
    {
        $store = new InMemoryActivityLogStore;
        $store->write(LogDataFactory::activity(['eventId' => 'evt-old']));
        unset($store->records['evt-old']['source']);
        $this->useStore($store);

        $list     = route('activity-logs.logs.index', [], false);
        $response = $this->get($list)->assertOk()->assertSee('orders-api');
        $this->assertSame([], $this->linkQueriesWith($response, $list, 'source'));

        $response = $this->get(route('activity-logs.logs.show', 'evt-old', false))
            ->assertOk()
            ->assertSeeInOrder(['Source', '—', 'Source app', '—', 'Source runtime', '—'])
            ->assertSee('orders-api · http');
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
            'actions'         => [],
            'actor_types'     => [],
            'entity_types'    => [],
            'services'        => [],
            'executions'      => [],
            'source_names'    => [],
            'source_apps'     => [],
            'source_runtimes' => [],
        ];
    }

    /**
     * @param  array<string, int>  $sources
     */
    private function storeWithOverview(array $sources = []): InMemoryActivityLogStore
    {
        $store           = new InMemoryActivityLogStore;
        $store->overview = new ActivityLogOverview(
            total: 10,
            successCount: 8,
            failureCount: 2,
            actions: [['action' => 'order.created', 'count' => 6], ['action' => 'user.login', 'count' => 4]],
            distinctActions: 37,
            actorTypes: ['user' => 9, 'system' => 1],
            buckets: [new ActivityLogOverviewBucket('2026-12-16T10:00:00.000+04:00', 8, 2)],
            sources: $sources,
        );

        return $store;
    }

    private function getOverview(): TestResponse
    {
        return $this->get(route('activity-logs.overview', ['range' => 'custom'] + self::WINDOW, false))->assertOk();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function getDetail(array $overrides = []): TestResponse
    {
        $data  = LogDataFactory::activity($overrides + ['eventId' => 'evt-1']);
        $store = new InMemoryActivityLogStore;
        $store->write($data);
        $this->useStore($store);

        return $this->get(route('activity-logs.logs.show', $data->eventId, false))->assertOk();
    }

    private function useStore(ActivityLogStore $store): void
    {
        app(AuditStores::class)->extend(AuditStores::ACTIVITY, 'memory', fn () => $store);
        config(['activity_logs.driver' => 'memory']);
    }
}
