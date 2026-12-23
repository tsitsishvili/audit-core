<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Mcp;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Enums\MetaKey;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditServer;
use Tsitsishvili\ElasticAudit\Mcp\McpAuditTrail;
use Tsitsishvili\ElasticAudit\Mcp\Tools\SearchActivityTool;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class McpToolAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->app->make(AuditStores::class)->extend(AuditStores::ACTIVITY, 'memory', fn () => new InMemoryActivityLogStore);
        config(['activity_logs.driver' => 'memory']);

        ElasticAuditMcp::auth(fn () => true);
    }

    protected function tearDown(): void
    {
        ElasticAuditMcp::auth(null);

        parent::tearDown();
    }

    public function test_a_token_without_the_required_ability_sees_no_tool(): void
    {
        config(['elastic_audit_mcp.token_ability' => 'mcp:use']);

        $this->serverFor($this->userWithToken(['orders:read']))->tools()->assertNotRegistered(SearchActivityTool::class);
        $this->serverFor($this->userWithToken(['mcp:use']))->tools()->assertRegistered(SearchActivityTool::class);
    }

    public function test_a_callback_that_returns_the_user_lets_nobody_in(): void
    {
        ElasticAuditMcp::auth(fn ($request) => $request->user());

        $this->serverFor($this->userWithToken(['mcp:use']))->tools()->assertNotRegistered(SearchActivityTool::class);

        ElasticAuditMcp::auth(fn ($request) => $request->user() !== null);

        $this->serverFor($this->userWithToken(['mcp:use']))->tools()->assertRegistered(SearchActivityTool::class);
    }

    public function test_the_client_name_is_cut_and_cleaned_before_it_is_audited(): void
    {
        $this->callWithClientName("Claude\r\n\u{202E}Code ".str_repeat('x', 5000));

        Queue::assertPushed(LogActivityJob::class, function (LogActivityJob $job): bool {
            $client = $job->data->metadata['client'];

            return $client === 'Claude Code '.str_repeat('x', 88);
        });
    }

    public function test_a_cut_client_name_never_ends_in_half_a_character(): void
    {
        $this->callWithClientName(str_repeat('ქ', 200));

        Queue::assertPushed(LogActivityJob::class, fn (LogActivityJob $job): bool => $job->data->metadata['client'] === str_repeat('ქ', 33));
    }

    /** @return array<string, array{mixed}> */
    public static function namesThatAreNotAName(): array
    {
        return [
            'only control characters' => ["\r\n\t"],
            'blank'                   => ['   '],
            'not a string'            => [['name' => 'x']],
            'invalid UTF-8'           => ["Claude\xC3\x28"],
        ];
    }

    #[DataProvider('namesThatAreNotAName')]
    public function test_a_client_name_with_nothing_printable_is_recorded_as_null(mixed $name): void
    {
        $this->callWithClientName($name);

        Queue::assertPushed(LogActivityJob::class, fn (LogActivityJob $job): bool => $job->data->metadata['client'] === null);
    }

    public function test_the_client_name_is_cut_in_the_laravel_log_too(): void
    {
        config(['activity_logs.enabled' => false, 'http_logs.enabled' => true]);
        Log::spy();

        app(McpAuditTrail::class)->record('search_http_logs', [], true, 0, [], str_repeat('x', 5000));

        Log::shouldHaveReceived('info')->once()->with('Elastic Audit MCP tool call', Mockery::on(
            fn (array $context): bool => $context['client'] === str_repeat('x', 100),
        ));
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [McpServiceProvider::class]);
    }

    /** The tools read request()->user(), which the route's auth middleware sets on a real request. */
    private function serverFor(Authenticatable $user): PendingTestResponse
    {
        request()->setUserResolver(fn () => $user);

        return ElasticAuditServer::actingAs($user);
    }

    private function callWithClientName(mixed $name): void
    {
        app(SearchActivityTool::class)->handle(
            new McpRequest([], [MetaKey::CLIENT_INFO->value => ['name' => $name]]),
            app(McpAuditTrail::class),
        );
    }

    /** @param  list<string>  $abilities  what Sanctum and Passport answer through tokenCan() */
    private function userWithToken(array $abilities): Authenticatable
    {
        return new class(['id' => 7, 'abilities' => $abilities]) extends GenericUser
        {
            public function tokenCan(string $ability): bool
            {
                return in_array($ability, $this->attributes['abilities'], true);
            }
        };
    }
}
