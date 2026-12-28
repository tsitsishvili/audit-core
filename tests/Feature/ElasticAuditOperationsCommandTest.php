<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tsitsishvili\ElasticAudit\Http\Middleware\AuthenticateMcp;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\IntBackedProvider;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class ElasticAuditOperationsCommandTest extends TestCase
{
    public function test_health_fails_when_no_mcp_auth_guard_can_be_chosen(): void
    {
        config(['elastic_audit_mcp.enabled' => true]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('MCP: no auth guard for the route: config/auth.php defines neither an api nor a sanctum guard. Set ELASTIC_AUDIT_MCP_GUARD to one of its guards.')
            ->doesntExpectOutputToContain('MCP: server registered')
            ->assertFailed();
    }

    public function test_health_fails_when_the_configured_mcp_guard_is_not_defined(): void
    {
        config([
            'elastic_audit_mcp.enabled' => true,
            'elastic_audit_mcp.guard'   => 'missing',
            'auth.guards.sanctum'       => ['driver' => 'session', 'provider' => 'users'],
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('MCP: ELASTIC_AUDIT_MCP_GUARD names auth guard [missing], which config/auth.php does not define.')
            ->assertFailed();
    }

    /** @return array<string, array{string, string}> */
    public static function undefinedMcpGuardMiddleware(): array
    {
        return [
            'alias'                 => ['auth:api', 'api'],
            'second of two guards'  => ['auth:web,api', 'api'],
            'class with parameters' => [Authenticate::using('api'), 'api'],
            'package authenticator' => [AuthenticateMcp::class.':api', 'api'],
        ];
    }

    #[DataProvider('undefinedMcpGuardMiddleware')]
    public function test_health_fails_when_mcp_middleware_names_an_undefined_auth_guard(string $middleware, string $guard): void
    {
        config(['elastic_audit_mcp.enabled' => true, 'elastic_audit_mcp.middleware' => [$middleware, 'throttle:60,1']]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain("MCP: middleware [{$middleware}] names auth guard [{$guard}], which config/auth.php does not define, so every request fails.")
            ->assertFailed();
    }

    public function test_health_reports_an_undefined_mcp_guard_in_json(): void
    {
        config(['elastic_audit_mcp.enabled' => true, 'elastic_audit_mcp.middleware' => ['auth:api', 'throttle:60,1']]);

        $this->assertSame(1, Artisan::call('elastic-audit:health', ['--json' => true]));
        $result = json_decode(Artisan::output(), true);

        $this->assertFalse($result['ok']);
        $this->assertContains([
            'status'  => 'error',
            'message' => 'MCP: middleware [auth:api] names auth guard [api], which config/auth.php does not define, so every request fails.',
        ], $result['checks']);
    }

    public function test_health_fails_when_the_default_guard_used_by_mcp_is_not_defined(): void
    {
        config([
            'elastic_audit_mcp.enabled'    => true,
            'elastic_audit_mcp.middleware' => ['auth'],
            'auth.defaults.guard'          => 'missing',
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('MCP: middleware [auth] names auth guard [missing], which config/auth.php does not define, so every request fails.')
            ->assertFailed();
    }

    public function test_health_names_the_risk_of_an_mcp_route_without_auth_middleware(): void
    {
        config(['elastic_audit_mcp.enabled' => true, 'elastic_audit_mcp.middleware' => ['throttle:60,1']]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('MCP: elastic_audit_mcp.middleware has no auth middleware, so only ElasticAuditMcp::auth() decides who gets in. Unless another middleware in that list logs people in, the route answers without a login.')
            ->doesntExpectOutputToContain('MCP: any token')
            ->expectsOutputToContain('MCP: server registered at /mcp/elastic-audit.');
    }

    public function test_health_says_that_any_token_of_the_guard_is_enough(): void
    {
        config(['elastic_audit_mcp.enabled' => true, 'auth.guards.sanctum' => ['driver' => 'session', 'provider' => 'users']]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('MCP: any token the sanctum guard accepts works here. Set ELASTIC_AUDIT_MCP_TOKEN_ABILITY (for example mcp:use) to accept only tokens issued for MCP.')
            ->expectsOutputToContain('MCP: server registered at /mcp/elastic-audit (auth guard: sanctum).');
    }

    public function test_health_names_the_required_token_ability(): void
    {
        config([
            'elastic_audit_mcp.enabled'       => true,
            'elastic_audit_mcp.token_ability' => 'mcp:use',
            'auth.guards.sanctum'             => ['driver' => 'session', 'provider' => 'users'],
        ]);

        $this->artisan('elastic-audit:health')
            ->doesntExpectOutputToContain('MCP: any token')
            ->expectsOutputToContain('MCP: server registered at /mcp/elastic-audit (auth guard: sanctum; token ability: mcp:use).');
    }

    /** @return array<string, array{string}> */
    public static function scopeMiddleware(): array
    {
        return [
            'Passport scope'     => ['scope:mcp:use'],
            'Passport scopes'    => ['scopes:mcp:use'],
            'Sanctum abilities'  => ['abilities:mcp:use'],
            'Sanctum ability'    => ['ability:mcp:use'],
            'a middleware class' => ['Laravel\\Sanctum\\Http\\Middleware\\CheckAbilities:mcp:use'],
        ];
    }

    #[DataProvider('scopeMiddleware')]
    public function test_health_leaves_out_the_token_note_when_middleware_checks_the_scope(string $middleware): void
    {
        config([
            'elastic_audit_mcp.enabled'    => true,
            'elastic_audit_mcp.middleware' => [AuthenticateMcp::class, $middleware, 'throttle:60,1'],
            'auth.guards.sanctum'          => ['driver' => 'session', 'provider' => 'users'],
        ]);

        $this->artisan('elastic-audit:health')
            ->doesntExpectOutputToContain('MCP: any token')
            ->expectsOutputToContain('MCP: server registered at /mcp/elastic-audit (auth guard: sanctum).');
    }

    public function test_health_fails_when_service_name_is_empty(): void
    {
        config(['app.name' => '']);
        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('app.name must be a non-empty string')
            ->assertFailed();
    }

    public function test_health_names_the_source_app(): void
    {
        // Without a storage driver installed, an enabled subsystem fails the run.
        config(['http_logs.enabled' => false, 'activity_logs.enabled' => false, 'elastic_audit.source_app' => ' Admin Panel ']);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('Source: app=admin-panel.')
            ->assertSuccessful();
    }

    public function test_health_says_events_store_only_the_runtime_without_a_source_app(): void
    {
        // Without a storage driver installed, an enabled subsystem fails the run.
        config(['http_logs.enabled' => false, 'activity_logs.enabled' => false, 'elastic_audit.source_app' => null]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('Source: no app is set (ELASTIC_AUDIT_SOURCE_APP); source.name holds only the runtime.')
            ->assertSuccessful();
    }

    public function test_health_command_fails_when_http_enum_config_is_invalid(): void
    {
        config([
            'http_logs.enabled'        => true,
            'http_logs.enums.provider' => 'App\\Enums\\ElasticAudit\\MissingProvider',
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('HTTP logs: enums.provider must be a string-backed enum')
            ->assertFailed();
    }

    public function test_health_does_not_count_an_unregistered_http_enum_as_an_error(): void
    {
        config([
            'http_logs.enabled'           => true,
            'http_logs.enums.provider'    => null,
            'http_logs.enums.event_type'  => null,
            'http_logs.enums.entity_type' => null,
        ]);

        Artisan::call('elastic-audit:health', ['--json' => true]);
        $checks = json_decode(Artisan::output(), true)['checks'];

        foreach (['provider', 'event_type', 'entity_type'] as $key) {
            $this->assertContains([
                'status'  => 'info',
                'message' => "HTTP logs: enums.{$key} is not set, so every value is logged as given.",
            ], $checks);
        }

        $errors = array_column(array_filter($checks, fn (array $check): bool => $check['status'] === 'error'), 'message');

        $this->assertSame([], array_values(array_filter($errors, fn (string $message): bool => str_contains($message, 'enums.'))));
    }

    public function test_health_command_rejects_integer_backed_http_enum(): void
    {
        config([
            'http_logs.enabled'        => true,
            'http_logs.enums.provider' => IntBackedProvider::class,
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('must be a string-backed enum')
            ->assertFailed();
    }

    public function test_health_command_rejects_invalid_http_capture_options(): void
    {
        config([
            'http_logs.enabled'                => true,
            'http_logs.sample_rate'            => 1.5,
            'http_logs.body_preview_bytes'     => 200,
            'http_logs.body_max_bytes'         => 100,
            'http_logs.body_capture_max_bytes' => 50,
            'http_logs.undecodable_body_mode'  => 'raw',
            'http_logs.payment_body_mode'      => 'raw',
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('sample_rate must be a number between 0.0 and 1.0')
            ->expectsOutputToContain('body byte limits must satisfy preview <= max <= capture')
            ->expectsOutputToContain('undecodable_body_mode must be metadata or preview')
            ->expectsOutputToContain('payment_body_mode must be metadata or preview')
            ->assertFailed();
    }

    public function test_health_command_fails_when_job_options_are_invalid(): void
    {
        config([
            'activity_logs.enabled'     => true,
            'activity_logs.job.tries'   => 0,
            'activity_logs.job.backoff' => ['10', '-1'],
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('Activity logs: job.tries')
            ->expectsOutputToContain('Activity logs: job.backoff')
            ->assertFailed();
    }

    public function test_health_command_rejects_fractional_job_options(): void
    {
        config([
            'activity_logs.enabled'           => true,
            'activity_logs.job.tries'         => 1.5,
            'activity_logs.job.timeout'       => '30.5',
            'activity_logs.job.batch_timeout' => 90.5,
            'activity_logs.job.backoff'       => ['10', '20.5'],
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('Activity logs: job.tries')
            ->expectsOutputToContain('Activity logs: job.timeout')
            ->expectsOutputToContain('Activity logs: job.batch_timeout')
            ->expectsOutputToContain('Activity logs: job.backoff')
            ->assertFailed();
    }
}
