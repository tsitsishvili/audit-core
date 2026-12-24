<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Mcp;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Mcp\Server\Testing\TestResponse;
use ReflectionClass;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditServer;
use Tsitsishvili\ElasticAudit\Mcp\Tools\AuditTool;
use Tsitsishvili\ElasticAudit\Mcp\Tools\ListFilterValuesTool;
use Tsitsishvili\ElasticAudit\Mcp\Tools\SearchActivityTool;
use Tsitsishvili\ElasticAudit\Mcp\Tools\SummarizeActivityTool;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverview;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverviewBucket;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class SummarizeActivityToolTest extends TestCase
{
    private InMemoryActivityLogStore $activity;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['app.timezone' => 'Asia/Tbilisi']);
        $this->travelTo(Carbon::parse('2026-12-24T12:00:00+04:00'));

        $this->activity = new InMemoryActivityLogStore;
        $stores         = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => new InMemoryHttpLogStore);
        $stores->extend(AuditStores::ACTIVITY, 'memory', fn () => $this->activity);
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
            'entity_type', 'entity_id', 'action', 'actor_type', 'actor_id', 'service', 'execution_type', 'execution_name',
            'source_name', 'source_app', 'source_runtime',
            'trace_id', 'request_id', 'success', 'from', 'to', 'order', 'page', 'per_page',
        ], array_keys(app(SearchActivityTool::class)->toArray()['inputSchema']['properties']));
    }

    public function test_it_shapes_the_overview(): void
    {
        $this->activity->overview = new ActivityLogOverview(
            total: 5210,
            successCount: 5180,
            failureCount: 30,
            actions: [['action' => 'order.updated', 'count' => 3100]],
            distinctActions: 37,
            actorTypes: ['user' => 4800, 'system' => 410],
            buckets: [new ActivityLogOverviewBucket('2026-12-23T12:00:00.000+04:00', 7, 1)],
        );

        $this->summarize([])
            ->assertOk()
            ->assertStructuredContentPaths([
                'total'              => 5210,
                'success'            => 5180,
                'failed'             => 30,
                'actions.0.action'   => 'order.updated',
                'actions.0.count'    => 3100,
                'distinct_actions'   => 37,
                'actor_types.user'   => 4800,
                'actor_types.system' => 410,
                'notice'             => AuditTool::NOTICE,
            ])
            ->assertStructuredContentMissingPath('timeline');

        $this->summarize(['timeline' => true])
            ->assertOk()
            ->assertStructuredContentPaths([
                'timeline.interval'          => 'hour',
                'timeline.buckets.0.start'   => '2026-12-23T12:00:00.000+04:00',
                'timeline.buckets.0.success' => 7,
                'timeline.buckets.0.failed'  => 1,
            ]);
    }

    public function test_action_rows_hold_only_the_action_and_its_count(): void
    {
        $this->activity->overview = new ActivityLogOverview(
            total: 3100,
            successCount: 3100,
            failureCount: 0,
            actions: [['action' => 'order.updated', 'count' => 3100, 'note' => 'internal-only']],
            distinctActions: 1,
            actorTypes: ['user' => 3100],
            buckets: [],
        );

        $this->summarize([])
            ->assertOk()
            ->assertStructuredContentPath('actions.0', ['action' => 'order.updated', 'count' => 3100])
            ->assertDontSee('internal-only');
    }

    public function test_the_filters_reach_the_store_without_the_servers_own_entries(): void
    {
        $filters = ['entity_type' => 'order', 'entity_id' => '4521', 'success' => true];

        $this->summarize($filters)->assertOk();

        $this->assertCount(1, $this->activity->overviewCalls);
        $this->assertEquals(
            $filters + [
                'exclude_action_prefix' => 'elastic_audit.mcp.',
                'from'                  => '2026-12-23T12:00:00.000+04:00',
                'to'                    => '2026-12-24T12:00:00.000+04:00',
                'interval'              => '1h',
                'timezone'              => 'Asia/Tbilisi',
            ],
            $this->activity->overviewCalls[0],
        );
    }

    public function test_an_empty_window_is_an_answer(): void
    {
        $this->summarize([])
            ->assertOk()
            ->assertStructuredContentPaths([
                'total'            => 0,
                'failed'           => 0,
                'actions'          => [],
                'distinct_actions' => 0,
                'actor_types'      => [],
            ]);
    }

    public function test_a_refusal_is_a_validation_message_and_is_not_audited(): void
    {
        $this->summarize(['from' => '2026-12-25'])->assertHasErrors(['starts after it ends']);

        $this->assertSame([], $this->activity->overviewCalls);
        Queue::assertNothingPushed();
    }

    public function test_a_call_is_audited_with_no_result_count(): void
    {
        $this->summarize(['action' => 'order.updated'])->assertOk();

        Queue::assertPushed(LogActivityJob::class, fn (LogActivityJob $job): bool => $job->data->entityId === 'summarize_activity'
            && $job->data->success === true
            && $job->data->metadata['result_count'] === 0);
    }

    public function test_it_is_listed_only_for_someone_who_may_read_activity(): void
    {
        ElasticAuditMcp::auth(fn ($request, $source) => $source === 'http');
        $this->serverFor()->tools()->assertNotRegistered(SummarizeActivityTool::class);

        ElasticAuditMcp::auth(fn () => true);
        $this->serverFor()->tools()->assertRegistered(SummarizeActivityTool::class);

        $tool = app(SummarizeActivityTool::class)->toArray();

        $this->assertSame('summarize_activity', $tool['name']);
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertSame([
            'entity_type', 'entity_id', 'action', 'actor_type', 'actor_id', 'service', 'execution_type', 'execution_name',
            'source_name', 'source_app', 'source_runtime',
            'trace_id', 'request_id', 'success', 'from', 'to', 'timeline',
        ], array_keys($tool['inputSchema']['properties']));
    }

    public function test_the_servers_instructions_name_both_summary_tools(): void
    {
        $instructions = (new ReflectionClass(ElasticAuditServer::class))->getDefaultProperties()['instructions'];

        $this->assertStringContainsString('summarize_activity', $instructions);
        $this->assertStringContainsString('summarize_http_logs', $instructions);
    }

    public function test_the_source_arguments_reach_the_store(): void
    {
        $this->summarize(['source_name' => 'api:queue', 'source_app' => 'api', 'source_runtime' => 'queue'])->assertOk();

        $filters = $this->activity->overviewCalls[0];

        $this->assertSame('api:queue', $filters['source']);
        $this->assertSame('api', $filters['source_app']);
        $this->assertSame('queue', $filters['source_runtime']);
        $this->assertArrayNotHasKey('source_name', $filters);
    }

    public function test_the_overview_names_the_top_sources(): void
    {
        $this->activity->overview = new ActivityLogOverview(
            total: 3,
            successCount: 3,
            failureCount: 0,
            actions: [],
            distinctActions: 0,
            actorTypes: [],
            buckets: [],
            sources: ['api:queue' => 3],
        );

        $this->summarize([])
            ->assertOk()
            ->assertStructuredContentPath('sources', ['api:queue' => 3]);
    }

    public function test_the_search_tool_filters_by_source_and_returns_it(): void
    {
        $this->activity->write(LogDataFactory::activity());
        $this->activity->write(LogDataFactory::activity([
            'source' => LogDataFactory::source(sourceApp: 'billing', sourceRuntime: 'queue'),
        ]));

        $this->serverFor()->tool(SearchActivityTool::class, ['source_name' => 'billing:queue'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'total'            => 1,
                'results.0.source' => ['app' => 'billing', 'runtime' => 'queue', 'name' => 'billing:queue'],
            ]);
    }

    public function test_a_raw_source_argument_never_becomes_a_filter(): void
    {
        $this->activity->write(LogDataFactory::activity());
        $this->activity->write(LogDataFactory::activity([
            'source' => LogDataFactory::source(sourceApp: 'billing', sourceRuntime: 'queue'),
        ]));

        $this->serverFor()->tool(SearchActivityTool::class, ['source' => 'billing:queue'])
            ->assertOk()
            ->assertStructuredContentPath('total', 2);

        $this->summarize(['source' => 'billing:queue'])->assertOk();
        $this->assertArrayNotHasKey('source', $this->activity->overviewCalls[0]);
    }

    public function test_a_source_name_over_200_characters_is_refused(): void
    {
        $arguments = ['source_name' => str_repeat('a', 201)];

        $this->serverFor()->tool(SearchActivityTool::class, $arguments)->assertHasErrors(['source name']);
        $this->summarize($arguments)->assertHasErrors(['source name']);

        $this->assertSame([], $this->activity->overviewCalls);
        Queue::assertNothingPushed();
    }

    public function test_list_filter_values_names_the_sources_of_both_logs(): void
    {
        $http  = new InMemoryHttpLogStore;
        $other = LogDataFactory::source(sourceApp: 'billing', sourceRuntime: 'queue');

        $this->app->make(AuditStores::class)->extend(AuditStores::HTTP, 'seeded', fn () => $http);
        config(['http_logs.driver' => 'seeded']);

        $http->write(LogDataFactory::http());
        $http->write(LogDataFactory::http(['source' => $other]));
        $this->activity->write(LogDataFactory::activity());
        $this->activity->write(LogDataFactory::activity(['source' => $other]));

        $response = $this->serverFor()->tool(ListFilterValuesTool::class, [])->assertOk();

        foreach (['activity', 'http'] as $log) {
            $response->assertStructuredContentPaths([
                "{$log}.source_names"    => ['orders:http', 'billing:queue'],
                "{$log}.source_apps"     => ['orders', 'billing'],
                "{$log}.source_runtimes" => ['http', 'queue'],
            ]);
        }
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
        return $this->serverFor()->tool(SummarizeActivityTool::class, $arguments);
    }
}
