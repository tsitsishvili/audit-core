<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Mcp;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Mcp\Server\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditServer;
use Tsitsishvili\ElasticAudit\Mcp\McpAuditTrail;
use Tsitsishvili\ElasticAudit\Mcp\Tools\AuditTool;
use Tsitsishvili\ElasticAudit\Mcp\Tools\SearchHttpLogsTool;
use Tsitsishvili\ElasticAudit\Mcp\Tools\SummarizeHttpLogsTool;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverviewBucket;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class SummarizeHttpLogsToolTest extends TestCase
{
    private InMemoryHttpLogStore $http;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['app.timezone' => 'Asia/Tbilisi']);
        $this->travelTo(Carbon::parse('2026-12-24T12:00:00+04:00'));

        $this->http = new InMemoryHttpLogStore;
        $stores     = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => $this->http);
        $stores->extend(AuditStores::ACTIVITY, 'memory', fn () => new InMemoryActivityLogStore);
        config(['http_logs.driver' => 'memory', 'activity_logs.driver' => 'memory']);

        ElasticAuditMcp::auth(fn () => true);
    }

    protected function tearDown(): void
    {
        ElasticAuditMcp::auth(null);

        parent::tearDown();
    }

    public function test_the_search_tool_still_lists_the_same_arguments(): void
    {
        $this->assertSame([
            'provider', 'event_type', 'direction', 'status_class', 'entity_id', 'request_id', 'external_id', 'trace_id',
            'service', 'execution_type', 'execution_name',
            'source_name', 'source_app', 'source_runtime', 'success', 'timeout', 'from', 'to', 'page', 'per_page',
        ], array_keys(app(SearchHttpLogsTool::class)->toArray()['inputSchema']['properties']));
    }

    public function test_it_shapes_the_overview(): void
    {
        $this->http->overview = new HttpLogOverview(
            total: 18240,
            statusClasses: ['2xx' => 17902, '4xx' => 211, '5xx' => 86],
            successCount: 17902,
            timeoutCount: 41,
            directions: ['outgoing' => 16100, 'incoming' => 2140],
            latencyAvgMs: 312.44,
            latencyP95Ms: 1139.94,
            providers: [['provider' => 'payment', 'count' => 18240, 'latency_avg_ms' => 312.44]],
            buckets: [],
        );

        $this->summarize([])
            ->assertOk()
            ->assertStructuredContentPaths([
                'total'                      => 18240,
                'success'                    => 17902,
                'failed'                     => 338,
                'timeouts'                   => 41,
                'status_classes.5xx'         => 86,
                'directions.incoming'        => 2140,
                'latency_ms.avg'             => 312.4,
                'latency_ms.p95'             => 1139.9,
                'providers.0.provider'       => 'payment',
                'providers.0.count'          => 18240,
                'providers.0.latency_avg_ms' => 312.4,
                'notice'                     => AuditTool::NOTICE,
            ])
            ->assertStructuredContentMissingPath('timeline');
    }

    public function test_the_filters_and_the_window_reach_the_store(): void
    {
        $filters = ['provider' => 'payment', 'direction' => 'outgoing', 'status_class' => '5xx', 'success' => false, 'timeout' => true];
        $window  = ['from' => '2026-12-23T12:00:00.000+04:00', 'to' => '2026-12-24T12:00:00.000+04:00'];

        $this->summarize($filters)
            ->assertOk()
            ->assertStructuredContentPaths([
                'window.from'     => $window['from'],
                'window.to'       => $window['to'],
                'window.timezone' => 'Asia/Tbilisi',
            ]);

        $this->assertCount(1, $this->http->overviewCalls);
        $this->assertEquals(
            $filters + $window + ['interval' => '1h', 'timezone' => 'Asia/Tbilisi'],
            $this->http->overviewCalls[0],
        );
    }

    public function test_given_dates_set_the_window_and_the_bucket_size(): void
    {
        $this->summarize(['from' => '2026-12-17', 'to' => '2026-12-23'])->assertOk();

        $this->assertSame('2026-12-17T00:00:00.000+04:00', $this->http->overviewCalls[0]['from']);
        $this->assertSame('2026-12-23T23:59:59.999+04:00', $this->http->overviewCalls[0]['to']);
        $this->assertSame('1d', $this->http->overviewCalls[0]['interval']);
    }

    public function test_the_timeline_comes_only_when_asked(): void
    {
        $this->http->overview = new HttpLogOverview(
            total: 3,
            statusClasses: ['2xx' => 2, '5xx' => 1],
            successCount: 2,
            timeoutCount: 0,
            directions: ['outgoing' => 3],
            latencyAvgMs: 100.26,
            latencyP95Ms: null,
            providers: [],
            buckets: [new HttpLogOverviewBucket('2026-12-23T12:00:00.000+04:00', 3, ['2xx' => 2, '5xx' => 1], 100.26, null)],
        );

        $this->summarize([])->assertOk()->assertStructuredContentMissingPath('timeline');

        $this->summarize(['timeline' => true])
            ->assertOk()
            ->assertStructuredContentPath('timeline.interval', 'hour')
            // The whole row, so a null latency must be present and not merely absent.
            ->assertStructuredContentPath('timeline.buckets.0', [
                'start'          => '2026-12-23T12:00:00.000+04:00',
                'count'          => 3,
                'status_classes' => ['2xx' => 2, '5xx' => 1],
                'latency_avg_ms' => 100.3,
                'latency_p95_ms' => null,
            ]);
    }

    public function test_an_empty_window_is_an_answer(): void
    {
        $this->summarize(['timeline' => true])
            ->assertOk()
            ->assertStructuredContentPaths([
                'total'            => 0,
                'failed'           => 0,
                'latency_ms'       => ['avg' => null, 'p95' => null],
                'providers'        => [],
                'timeline.buckets' => [],
            ]);
    }

    public function test_refusals_are_validation_messages_and_are_not_audited(): void
    {
        $this->summarize(['from' => '2026-12-25'])->assertHasErrors(['starts after it ends']);
        $this->summarize(['from' => '2016-01-01'])->assertHasErrors(['at most 3660 days']);
        $this->summarize(['from' => '2026-09-01', 'to' => '2026-12-23', 'timeline' => true])->assertHasErrors(['at most 92 days']);

        $this->assertSame([], $this->http->overviewCalls);
        Queue::assertNothingPushed();
    }

    public function test_a_date_that_cannot_be_read_is_a_validation_message_and_is_not_audited(): void
    {
        $this->summarize(['from' => '2026-12-01 +9000 years'])->assertHasErrors(['cannot be read']);
        $this->summarize(['to' => '2026-12-01 +9000 years'])->assertHasErrors(['cannot be read']);

        $this->assertSame([], $this->http->overviewCalls);
        Queue::assertNothingPushed();
    }

    public function test_a_store_failure_is_the_generic_error_and_is_audited(): void
    {
        $broken = Mockery::mock(HttpLogStore::class);
        $broken->shouldReceive('overview')->andThrow(new RuntimeException('connection refused by es-internal-7:9200'));
        $this->app->make(AuditStores::class)->extend(AuditStores::HTTP, 'broken', fn () => $broken);
        config(['http_logs.driver' => 'broken']);

        $this->summarize([])
            ->assertHasErrors([AuditTool::FAILED])
            ->assertDontSee('es-internal-7');

        Queue::assertPushed(LogActivityJob::class, fn (LogActivityJob $job): bool => $job->data->entityId === 'summarize_http_logs'
            && $job->data->success === false);
    }

    public function test_a_call_is_audited_with_its_arguments_and_no_result_count(): void
    {
        $this->summarize(['provider' => 'payment'])->assertOk();

        Queue::assertPushed(LogActivityJob::class, fn (LogActivityJob $job): bool => $job->data->action === McpAuditTrail::ACTION
            && $job->data->entityId === 'summarize_http_logs'
            && $job->data->success === true
            && $job->data->metadata['arguments'] === ['provider' => 'payment']
            && $job->data->metadata['result_count'] === 0);
    }

    public function test_it_is_listed_only_for_someone_who_may_read_http(): void
    {
        ElasticAuditMcp::auth(fn ($request, $source) => $source === 'activity');
        $this->serverFor()->tools()->assertNotRegistered(SummarizeHttpLogsTool::class);

        ElasticAuditMcp::auth(fn () => true);
        $this->serverFor()->tools()->assertRegistered(SummarizeHttpLogsTool::class);

        $tool = app(SummarizeHttpLogsTool::class)->toArray();

        $this->assertSame('summarize_http_logs', $tool['name']);
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertSame([
            'provider', 'event_type', 'direction', 'status_class', 'entity_id', 'request_id', 'external_id', 'trace_id',
            'service', 'execution_type', 'execution_name',
            'source_name', 'source_app', 'source_runtime', 'success', 'timeout', 'from', 'to', 'timeline',
        ], array_keys($tool['inputSchema']['properties']));
    }

    public function test_the_source_arguments_reach_the_store(): void
    {
        $this->summarize(['source_name' => 'api:queue', 'source_app' => 'api', 'source_runtime' => 'queue'])->assertOk();

        $filters = $this->http->overviewCalls[0];

        $this->assertSame('api:queue', $filters['source']);
        $this->assertSame('api', $filters['source_app']);
        $this->assertSame('queue', $filters['source_runtime']);
        $this->assertArrayNotHasKey('source_name', $filters);
    }

    public function test_the_overview_names_the_top_sources(): void
    {
        $this->http->overview = new HttpLogOverview(
            total: 3,
            statusClasses: ['2xx' => 3],
            successCount: 3,
            timeoutCount: 0,
            directions: ['outgoing' => 3],
            latencyAvgMs: null,
            latencyP95Ms: null,
            providers: [],
            buckets: [],
            sources: ['api:queue' => 3],
        );

        $this->summarize([])
            ->assertOk()
            ->assertStructuredContentPath('sources', ['api:queue' => 3]);
    }

    public function test_the_search_tool_filters_by_source_and_returns_it(): void
    {
        $this->http->write(LogDataFactory::http());
        $this->http->write(LogDataFactory::http([
            'source' => LogDataFactory::source(sourceApp: 'billing', sourceRuntime: 'queue'),
        ]));

        $this->serverFor()->tool(SearchHttpLogsTool::class, ['source_name' => 'billing:queue'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'total'            => 1,
                'results.0.source' => ['app' => 'billing', 'runtime' => 'queue', 'name' => 'billing:queue'],
            ]);
    }

    public function test_a_raw_source_argument_never_becomes_a_filter(): void
    {
        $this->http->write(LogDataFactory::http());
        $this->http->write(LogDataFactory::http([
            'source' => LogDataFactory::source(sourceApp: 'billing', sourceRuntime: 'queue'),
        ]));

        $this->serverFor()->tool(SearchHttpLogsTool::class, ['source' => 'billing:queue'])
            ->assertOk()
            ->assertStructuredContentPath('total', 2);

        $this->summarize(['source' => 'billing:queue'])->assertOk();
        $this->assertArrayNotHasKey('source', $this->http->overviewCalls[0]);
    }

    public function test_a_source_name_over_200_characters_is_refused(): void
    {
        $arguments = ['source_name' => str_repeat('a', 201)];

        $this->serverFor()->tool(SearchHttpLogsTool::class, $arguments)->assertHasErrors(['source name']);
        $this->summarize($arguments)->assertHasErrors(['source name']);

        $this->assertSame([], $this->http->overviewCalls);
        Queue::assertNothingPushed();
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [McpServiceProvider::class]);
    }

    private function serverFor(): PendingTestResponse
    {
        return ElasticAuditServer::actingAs((new User)->forceFill(['id' => 7]));
    }

    private function summarize(array $arguments): TestResponse
    {
        return $this->serverFor()->tool(SummarizeHttpLogsTool::class, $arguments);
    }
}
