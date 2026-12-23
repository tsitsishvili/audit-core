<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Mcp;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class ElasticAuditMcpTest extends TestCase
{
    protected function tearDown(): void
    {
        ElasticAuditMcp::auth(null);

        parent::tearDown();
    }

    public function test_without_a_callback_only_local_is_allowed(): void
    {
        $this->app['env'] = 'production';
        $this->assertFalse(ElasticAuditMcp::allows(Request::create('/'), 'activity'));

        $this->app['env'] = 'local';
        $this->assertTrue(ElasticAuditMcp::allows(Request::create('/'), 'activity'));
    }

    public function test_callback_decides_per_source(): void
    {
        $this->app['env'] = 'production';
        config(['http_logs.enabled' => true]);
        ElasticAuditMcp::auth(fn ($r, $s) => $s === 'activity');

        $this->assertTrue(ElasticAuditMcp::allows(Request::create('/'), 'activity'));
        $this->assertFalse(ElasticAuditMcp::allows(Request::create('/'), 'http'));
    }

    public function test_source_that_is_not_captured_is_never_allowed(): void
    {
        config(['http_logs.enabled' => false]);
        ElasticAuditMcp::auth(fn () => true);

        $this->assertFalse(ElasticAuditMcp::allows(Request::create('/'), 'http'));
    }

    public function test_throwing_callback_denies(): void
    {
        ElasticAuditMcp::auth(fn () => throw new RuntimeException('boom'));

        $this->assertFalse(ElasticAuditMcp::allows(Request::create('/'), 'activity'));
    }

    /** @return array<string, array{mixed}> */
    public static function truthyValuesThatAreNotTrue(): array
    {
        return [
            'an integer' => [1],
            'a string'   => ['yes'],
            'an array'   => [['admin']],
            'an object'  => [new stdClass],
            'a user'     => [new GenericUser(['id' => 1])],
            'null'       => [null],
        ];
    }

    #[DataProvider('truthyValuesThatAreNotTrue')]
    public function test_only_true_from_the_callback_allows(mixed $returned): void
    {
        ElasticAuditMcp::auth(fn () => $returned);

        $this->assertFalse(ElasticAuditMcp::allows(Request::create('/'), 'activity'));
    }

    public function test_no_token_ability_is_required_by_default(): void
    {
        $this->assertNull(config('elastic_audit_mcp.token_ability'));
        $this->assertNull(ElasticAuditMcp::tokenAbility());

        config(['elastic_audit_mcp.token_ability' => '  ']);
        $this->assertNull(ElasticAuditMcp::tokenAbility());

        ElasticAuditMcp::auth(fn () => true);
        $this->assertTrue(ElasticAuditMcp::allows($this->requestAs(null), 'activity'));
    }

    public function test_a_required_token_ability_must_be_on_the_callers_token(): void
    {
        config(['elastic_audit_mcp.token_ability' => ' mcp:use ']);
        ElasticAuditMcp::auth(fn () => true);

        $this->assertSame('mcp:use', ElasticAuditMcp::tokenAbility());
        $this->assertFalse(ElasticAuditMcp::allows($this->requestAs(null), 'activity'), 'nobody is logged in');
        $this->assertFalse(ElasticAuditMcp::allows($this->requestAs(new GenericUser(['id' => 1])), 'activity'), 'the user has no tokens');
        $this->assertFalse(ElasticAuditMcp::allows($this->requestAs($this->userWithToken(['orders:read'])), 'activity'), 'the token lacks the ability');
        $this->assertTrue(ElasticAuditMcp::allows($this->requestAs($this->userWithToken(['orders:read', 'mcp:use'])), 'activity'));
    }

    public function test_the_token_ability_is_checked_before_the_callback_and_in_local(): void
    {
        config(['elastic_audit_mcp.token_ability' => 'mcp:use']);
        $called = false;
        ElasticAuditMcp::auth(function () use (&$called): bool {
            $called = true;

            return true;
        });

        $this->assertFalse(ElasticAuditMcp::allows($this->requestAs($this->userWithToken([])), 'activity'));
        $this->assertFalse($called);

        ElasticAuditMcp::auth(null);
        $this->app['env'] = 'local';

        $this->assertFalse(ElasticAuditMcp::allows($this->requestAs($this->userWithToken([])), 'activity'));
        $this->assertTrue(ElasticAuditMcp::allows($this->requestAs($this->userWithToken(['mcp:use'])), 'activity'));
    }

    public function test_unknown_source_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ElasticAuditMcp::captured('kibana');
    }

    public function test_allowed_sources_filters_the_list(): void
    {
        $this->app['env'] = 'production';
        config(['http_logs.enabled' => true, 'elastic_audit_metrics.enabled' => true]);
        ElasticAuditMcp::auth(fn ($r, $s) => $s === 'activity');

        $this->assertSame(
            ['activity'],
            ElasticAuditMcp::allowedSources(Request::create('/'), ['activity', 'http', 'metrics'])
        );
    }

    public function test_laravel_mcp_version_check_follows_caret_one_three(): void
    {
        $this->assertTrue(ElasticAuditMcp::laravelMcpSupported());

        foreach (['1.3.0.0', '1.9.2.0', '1.9999999.9999999.9999999-dev', 'dev-main', null] as $version) {
            $this->assertTrue(ElasticAuditMcp::laravelMcpVersionSupported($version), (string) $version);
        }

        foreach (['1.2.5.0', '1.2.9999999.9999999-dev', '0.9.0.0', '2.0.0.0', '2.0.0.0-beta1'] as $version) {
            $this->assertFalse(ElasticAuditMcp::laravelMcpVersionSupported($version), $version);
        }
    }

    private function requestAs(?Authenticatable $user): Request
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    /** @param  list<string>  $abilities  what Sanctum and Passport answer through tokenCan() */
    private function userWithToken(array $abilities): Authenticatable
    {
        return new class(['id' => 1, 'abilities' => $abilities]) extends GenericUser
        {
            public function tokenCan(string $ability): bool
            {
                return in_array($ability, $this->attributes['abilities'], true);
            }
        };
    }
}
