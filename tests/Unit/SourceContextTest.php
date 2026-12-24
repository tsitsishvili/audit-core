<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use Illuminate\Http\Request;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\Enums\HttpDirection;
use Tsitsishvili\ElasticAudit\Support\SourceContext;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEntityType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestProvider;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class SourceContextTest extends TestCase
{
    /** @var array<int, string>|null */
    private ?array $originalArgv = null;

    protected function setUp(): void
    {
        parent::setUp();

        SourceContext::flush();
        $this->originalArgv = $_SERVER['argv'] ?? null;
    }

    protected function tearDown(): void
    {
        SourceContext::flush();

        if ($this->originalArgv === null) {
            unset($_SERVER['argv']);
        } else {
            $_SERVER['argv'] = $this->originalArgv;
        }

        parent::tearDown();
    }

    public function test_composes_the_name_from_app_and_runtime(): void
    {
        config()->set('elastic_audit.source_app', 'api');
        SourceContext::useRuntime('queue');

        $source = SourceContext::resolve();

        $this->assertSame('api', $source->app);
        $this->assertSame('queue', $source->runtime);
        $this->assertSame('api:queue', $source->name);
    }

    public function test_name_falls_back_to_the_runtime_when_no_app_is_configured(): void
    {
        config()->set('elastic_audit.source_app', null);
        SourceContext::useRuntime('http');

        $source = SourceContext::resolve();

        $this->assertNull($source->app);
        $this->assertSame('http', $source->name);
    }

    public function test_app_name_is_normalized(): void
    {
        config()->set('elastic_audit.source_app', '  Admin Panel  ');

        $this->assertSame('admin-panel', SourceContext::resolve()->app);
    }

    public function test_app_name_preserves_supported_separators(): void
    {
        config()->set('elastic_audit.source_app', 'Admin.API_V2-Blue');

        $this->assertSame('admin.api_v2-blue', SourceContext::resolve()->app);
    }

    public function test_app_name_cannot_contain_the_runtime_separator(): void
    {
        config()->set('elastic_audit.source_app', 'admin:api');
        SourceContext::useRuntime('http');

        // Keeping ':' out of the app name leaves exactly one in the composed name.
        $source = SourceContext::resolve();

        $this->assertSame('admin-api', $source->app);
        $this->assertSame('admin-api:http', $source->name);
    }

    public function test_capped_app_name_does_not_end_in_a_separator(): void
    {
        config()->set('elastic_audit.source_app', str_repeat('a', 63).' checkout');

        $this->assertSame(str_repeat('a', 63), SourceContext::resolve()->app);
    }

    public function test_blank_app_name_is_stored_as_null(): void
    {
        config()->set('elastic_audit.source_app', '   ');

        $this->assertNull(SourceContext::resolve()->app);
    }

    public function test_app_name_is_capped_in_length(): void
    {
        config()->set('elastic_audit.source_app', str_repeat('a', 200));

        $this->assertSame(64, strlen((string) SourceContext::resolve()->app));
    }

    public function test_both_subsystems_share_one_configured_app_name(): void
    {
        config()->set('elastic_audit.source_app', 'admin');
        $payload = new RedactedHttpPayload([], null, null, null, false);

        $http = HttpLogData::make(
            provider: TestProvider::Delivery,
            eventType: TestEventType::DeliveryOrderCreate,
            direction: HttpDirection::Outgoing,
            httpMethod: 'POST',
            httpUrl: 'https://delivery.example/orders',
            latencyMs: 50,
            context: HttpLogContext::forEntity(entityType: TestEntityType::Order, entityId: '1'),
            request: $payload,
            response: $payload,
        );
        $activity = ActivityLogData::make('order.updated', ActivityLogContext::forActor(
            actorType: 'user',
            actorId: 5,
            entityType: 'order',
            entityId: '10',
        ));

        $this->assertSame('admin', $http->source->sourceApp);
        $this->assertSame('admin', $activity->source->sourceApp);
    }

    #[DataProvider('valuesThatAreNotAName')]
    public function test_a_source_app_that_is_not_a_string_is_stored_as_null(mixed $value): void
    {
        config()->set('elastic_audit.source_app', $value);
        SourceContext::useRuntime('http');

        $this->assertNull(SourceContext::resolve()->app);
        $this->assertSame('http', SourceContext::resolve()->name);
    }

    public static function valuesThatAreNotAName(): array
    {
        return ['array' => [['api']], 'integer' => [7], 'true' => [true], 'only symbols' => ['::: ///']];
    }

    public function test_the_app_is_read_from_the_package_config_file(): void
    {
        $this->assertArrayHasKey('source_app', config('elastic_audit'));
    }

    public function test_elastic_audit_source_app_wins_over_log_source_app(): void
    {
        $names    = ['ELASTIC_AUDIT_SOURCE_APP', 'LOG_SOURCE_APP'];
        $original = [];

        foreach ($names as $name) {
            $original[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        }

        $read = static function (?string $elasticAuditSourceApp, ?string $logSourceApp) use ($names): mixed {
            foreach (array_combine($names, [$elasticAuditSourceApp, $logSourceApp]) as $name => $value) {
                if ($value === null) {
                    unset($_SERVER[$name], $_ENV[$name]);
                    putenv($name);
                } else {
                    $_SERVER[$name] = $_ENV[$name] = $value;
                    putenv("{$name}={$value}");
                }
            }

            return (require __DIR__.'/../../config/elastic_audit.php')['source_app'];
        };

        try {
            $this->assertSame('first', $read('first', 'second'));
            $this->assertSame('second', $read(null, 'second'));
            $this->assertNull($read(null, null));
        } finally {
            foreach ($original as $name => [$server, $env, $process]) {
                unset($_SERVER[$name], $_ENV[$name]);

                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }

                if ($env !== null) {
                    $_ENV[$name] = $env;
                }

                putenv($process === false ? $name : "{$name}={$process}");
            }
        }
    }

    public function test_unreadable_configuration_falls_back_to_the_sapi_runtime(): void
    {
        $config = $this->app['config'];

        $this->app->instance('config', new class
        {
            public function get(string $key, mixed $default = null): mixed
            {
                throw new RuntimeException('config unavailable');
            }
        });

        try {
            $source = SourceContext::resolve();
        } finally {
            $this->app->instance('config', $config);
        }

        // The suite runs under the CLI SAPI, so 'http' would be the wrong guess.
        $this->assertNull($source->app);
        $this->assertSame('cli', $source->runtime);
    }

    public function test_synthetic_console_request_is_detected_as_cli(): void
    {
        $_SERVER['argv'] = ['artisan', 'orders:sync'];

        $this->assertInstanceOf(Request::class, $this->app->make('request'));
        $this->assertSame('cli', SourceContext::resolve()->runtime);
    }

    public function test_active_http_request_is_detected_inside_a_cli_hosted_server(): void
    {
        $_SERVER['argv'] = ['artisan', 'octane:start'];
        $this->app->instance('request', Request::create('https://api.example/orders', 'GET'));

        $this->assertSame('http', SourceContext::resolve()->runtime);
    }

    public function test_queue_and_schedule_state_take_precedence_over_an_active_http_request(): void
    {
        $_SERVER['argv'] = ['artisan', 'octane:start'];
        $this->app->instance('request', Request::create('https://api.example/orders', 'GET'));

        SourceContext::enterQueue();
        $this->assertSame('queue', SourceContext::resolve()->runtime);
        SourceContext::leaveQueue();

        SourceContext::enterSchedule();
        $this->assertSame('schedule', SourceContext::resolve()->runtime);
    }

    public function test_explicit_runtime_takes_precedence_over_an_active_http_request(): void
    {
        $_SERVER['argv'] = ['artisan', 'octane:start'];
        $this->app->instance('request', Request::create('https://api.example/orders', 'GET'));
        SourceContext::useRuntime('cli');

        $this->assertSame('cli', SourceContext::resolve()->runtime);
    }

    public function test_queue_worker_command_is_detected_as_queue(): void
    {
        $_SERVER['argv'] = ['artisan', 'queue:work', '--queue=default'];

        $this->assertSame('queue', SourceContext::resolve()->runtime);
    }

    public function test_scheduler_command_is_detected_as_schedule(): void
    {
        $_SERVER['argv'] = ['artisan', 'schedule:run'];

        $this->assertSame('schedule', SourceContext::resolve()->runtime);
    }

    public function test_leading_options_do_not_hide_the_command(): void
    {
        $_SERVER['argv'] = ['artisan', '--no-interaction', 'queue:work'];

        $this->assertSame('queue', SourceContext::resolve()->runtime);
    }

    public function test_environment_option_value_is_not_mistaken_for_the_command(): void
    {
        $_SERVER['argv'] = ['artisan', '--env', 'production', 'queue:work'];

        $this->assertSame('queue', SourceContext::resolve()->runtime);

        $_SERVER['argv'] = ['artisan', '--env=production', 'schedule:run'];

        $this->assertSame('schedule', SourceContext::resolve()->runtime);
    }

    public function test_job_processing_flag_wins_over_the_command_line(): void
    {
        $_SERVER['argv'] = ['artisan', 'orders:sync'];

        SourceContext::enterQueue();
        $this->assertSame('queue', SourceContext::resolve()->runtime);

        SourceContext::leaveQueue();
        $this->assertSame('cli', SourceContext::resolve()->runtime);
    }

    public function test_scheduled_task_flag_wins_over_the_command_line(): void
    {
        $_SERVER['argv'] = ['artisan', 'orders:sync'];

        SourceContext::enterSchedule();
        $this->assertSame('schedule', SourceContext::resolve()->runtime);

        SourceContext::leaveSchedule();
        $this->assertSame('cli', SourceContext::resolve()->runtime);
    }

    public function test_nested_jobs_keep_the_queue_runtime_until_the_outermost_finishes(): void
    {
        $_SERVER['argv'] = ['artisan', 'orders:sync'];

        SourceContext::enterQueue();
        SourceContext::enterQueue();
        SourceContext::leaveQueue();

        $this->assertSame('queue', SourceContext::resolve()->runtime);
    }

    public function test_declared_runtime_overrides_detection(): void
    {
        $_SERVER['argv'] = ['artisan', 'orders:sync'];

        SourceContext::useRuntime('schedule');

        $this->assertSame('schedule', SourceContext::resolve()->runtime);
    }

    public function test_declared_runtime_wins_over_the_queue_flag(): void
    {
        SourceContext::useRuntime('schedule');
        SourceContext::enterQueue();

        $this->assertSame('schedule', SourceContext::resolve()->runtime);
    }

    public function test_declared_runtime_is_cleared_with_null(): void
    {
        $_SERVER['argv'] = ['artisan', 'orders:sync'];

        SourceContext::useRuntime('http');
        SourceContext::useRuntime(null);

        $this->assertSame('cli', SourceContext::resolve()->runtime);
    }

    public function test_declaring_an_unknown_runtime_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown source runtime [worker]');

        SourceContext::useRuntime('worker');
    }

    public function test_as_runtime_applies_only_for_the_callback(): void
    {
        $_SERVER['argv'] = ['artisan', 'orders:sync'];

        $inside = SourceContext::asRuntime('schedule', fn (): string => SourceContext::resolve()->runtime);

        $this->assertSame('schedule', $inside);
        $this->assertSame('cli', SourceContext::resolve()->runtime);
    }

    public function test_as_runtime_returns_the_callback_result(): void
    {
        $this->assertSame(42, SourceContext::asRuntime('cli', fn (): int => 42));
    }

    public function test_as_runtime_restores_the_previous_runtime_when_the_callback_throws(): void
    {
        SourceContext::useRuntime('http');

        try {
            SourceContext::asRuntime('schedule', function (): void {
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
            // Expected; the point is the restored state below.
        }

        $this->assertSame('http', SourceContext::resolve()->runtime);
    }

    public function test_as_runtime_nests(): void
    {
        $_SERVER['argv'] = ['artisan', 'orders:sync'];

        SourceContext::asRuntime('schedule', function (): void {
            SourceContext::asRuntime('queue', function (): void {
                $this->assertSame('queue', SourceContext::resolve()->runtime);
            });

            $this->assertSame('schedule', SourceContext::resolve()->runtime);
        });

        $this->assertSame('cli', SourceContext::resolve()->runtime);
    }
}
