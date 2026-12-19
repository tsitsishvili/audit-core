<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tsitsishvili\ElasticAudit\Contracts\ActiveTraceProvider;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\Facades\ActivityLog;
use Tsitsishvili\ElasticAudit\Facades\HttpLog;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Jobs\LogHttpRequestJob;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Services\MetricsRecorder;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEntityType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestProvider;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

/** The core provider on its own, as an application without the Elasticsearch package runs it. */
class CoreProviderTest extends TestCase
{
    private InMemoryHttpLogStore $http;

    protected function setUp(): void
    {
        parent::setUp();

        Dashboard::auth(fn () => true);

        $this->http = new InMemoryHttpLogStore;
        $activity   = new InMemoryActivityLogStore;
        $stores     = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => $this->http);
        $stores->extend(AuditStores::ACTIVITY, 'memory', fn () => $activity);
        config(['http_logs.enabled' => true, 'http_logs.driver' => 'memory', 'activity_logs.driver' => 'memory']);
    }

    protected function tearDown(): void
    {
        Dashboard::auth(null);

        parent::tearDown();
    }

    public function test_core_provider_alone_boots_and_logs_without_elasticsearch(): void
    {
        Bus::fake();
        Http::fake(['https://provider.example/*' => Http::response(['ok' => true], 200)]);

        HttpLog::make(
            provider: TestProvider::Delivery,
            eventType: TestEventType::DeliveryOrderCreate,
            context: HttpLogContext::forEntity(entityType: TestEntityType::Order, entityId: '42'),
        )->post('https://provider.example/orders', ['order_id' => 42]);

        ActivityLog::record(
            action: 'order.updated',
            context: ActivityLogContext::forActor(actorType: 'user', actorId: 1, entityType: 'order', entityId: '42'),
        );

        Bus::assertDispatched(LogHttpRequestJob::class);
        Bus::assertDispatched(LogActivityJob::class);
        $this->assertFalse($this->app->bound(LogElasticsearchClientInterface::class));
        $this->assertFalse($this->app->make(AuditStores::class)->has(AuditStores::HTTP, 'elasticsearch'));

        $this->get(route('http-logs.overview', [], false))->assertOk();
    }

    public function test_core_alone_merges_the_metrics_config_and_binds_the_recorder(): void
    {
        $this->assertSame('elasticsearch', config('elastic_audit_metrics.driver'));
        $this->assertFalse(config('elastic_audit_metrics.enabled'));
        $this->assertSame('auto', config('elastic_audit_metrics.profiles.driver'));
        $this->assertTrue($this->app->bound(MetricsRecorder::class));
        $this->assertSame($this->app->make(MetricsRecorder::class), $this->app->make(ActiveTraceProvider::class));
    }

    public function test_dashboards_link_only_to_the_metrics_routes_that_exist(): void
    {
        // A metrics config file kept from an earlier install switches the dashboard on, but without a metrics store
        // only trace search is registered, not the Performance pages.
        config(['elastic_audit_metrics.dashboard.enabled' => true]);
        $this->http->write(LogDataFactory::http(['eventId' => 'evt-1']));

        foreach ([route('http-logs.overview', [], false), route('http-logs.logs.index', [], false), route('http-logs.logs.show', 'evt-1', false)] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertDontSee('/metrics/transactions', false)
                ->assertDontSee('/metrics/functions', false)
                ->assertSee('Find trace or request ID');
        }
    }
}
