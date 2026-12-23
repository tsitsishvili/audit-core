<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Dashboard;

use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverview;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverviewBucket;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class ActivityDashboardStoreTest extends TestCase
{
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
        $store->method('overview')->willThrowException(new \RuntimeException('boom at elastic.internal'));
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

    private function useStore(ActivityLogStore $store): void
    {
        app(AuditStores::class)->extend(AuditStores::ACTIVITY, 'memory', fn () => $store);
        config(['activity_logs.driver' => 'memory']);
    }
}
