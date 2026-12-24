<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Bus\Queueable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Throwable;
use Tsitsishvili\ElasticAudit\Support\SourceContext;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class SourceContextIntegrationTest extends TestCase
{
    /** @var list<array{event: class-string, runtime: string}> */
    private array $runtimeEvents = [];

    /** @var array<int, string>|null */
    private ?array $originalArgv = null;

    protected function setUp(): void
    {
        parent::setUp();

        SourceContext::flush();
        SourceContextIntegrationRecorder::reset();

        $this->originalArgv = $_SERVER['argv'] ?? null;
        $_SERVER['argv']    = ['artisan', 'source-context:test'];

        $this->listenForRuntimeEvents();
    }

    protected function tearDown(): void
    {
        SourceContext::flush();
        SourceContextIntegrationRecorder::reset();

        if ($this->originalArgv === null) {
            unset($_SERVER['argv']);
        } else {
            $_SERVER['argv'] = $this->originalArgv;
        }

        parent::tearDown();
    }

    public function test_successful_sync_job_uses_queue_runtime_and_cleans_up_after_laravel_events(): void
    {
        $this->bus()->dispatchSync(new SourceContextIntegrationJob('success'));

        $this->assertSame([
            'success.handle' => SourceContext::RUNTIME_QUEUE,
        ], SourceContextIntegrationRecorder::runtimes());
        $this->assertSame([
            ['event' => JobProcessing::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobProcessed::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobAttempted::class, 'runtime' => SourceContext::RUNTIME_CLI],
        ], $this->runtimeEvents);
        $this->assertSame(SourceContext::RUNTIME_CLI, SourceContext::resolve()->runtime);
    }

    public function test_failed_sync_job_keeps_queue_runtime_through_failure_and_cleans_up(): void
    {
        try {
            $this->bus()->dispatchSync(new SourceContextIntegrationJob('failure', fails: true));
            $this->fail('The integration probe job should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Integration probe [failure] failed.', $exception->getMessage());
        }

        $this->assertSame([
            'failure.handle' => SourceContext::RUNTIME_QUEUE,
            'failure.failed' => SourceContext::RUNTIME_QUEUE,
        ], SourceContextIntegrationRecorder::runtimes());
        $this->assertSame([
            ['event' => JobProcessing::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobExceptionOccurred::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobFailed::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobAttempted::class, 'runtime' => SourceContext::RUNTIME_CLI],
        ], $this->runtimeEvents);
        $this->assertSame(SourceContext::RUNTIME_CLI, SourceContext::resolve()->runtime);
    }

    public function test_nested_sync_job_returns_to_the_outer_queue_scope_until_the_outer_attempt_finishes(): void
    {
        $this->bus()->dispatchSync(new SourceContextIntegrationJob('outer', nested: 'inner'));

        $this->assertSame([
            'outer.handle'       => SourceContext::RUNTIME_QUEUE,
            'inner.handle'       => SourceContext::RUNTIME_QUEUE,
            'outer.after_nested' => SourceContext::RUNTIME_QUEUE,
        ], SourceContextIntegrationRecorder::runtimes());
        $this->assertSame([
            ['event' => JobProcessing::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobProcessing::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobProcessed::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobAttempted::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobProcessed::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobAttempted::class, 'runtime' => SourceContext::RUNTIME_CLI],
        ], $this->runtimeEvents);
        $this->assertSame(SourceContext::RUNTIME_CLI, SourceContext::resolve()->runtime);
    }

    public function test_successful_scheduled_closure_uses_schedule_runtime_and_cleans_up(): void
    {
        $this->schedule()->call(static function (): void {
            SourceContextIntegrationRecorder::record('schedule.handle');
        })->everyMinute();

        $this->artisan('schedule:run')->assertExitCode(0);

        $this->assertSame([
            'schedule.handle' => SourceContext::RUNTIME_SCHEDULE,
        ], SourceContextIntegrationRecorder::runtimes());
        $this->assertSame([
            ['event' => ScheduledTaskStarting::class, 'runtime' => SourceContext::RUNTIME_SCHEDULE],
            ['event' => ScheduledTaskFinished::class, 'runtime' => SourceContext::RUNTIME_CLI],
        ], $this->runtimeEvents);
        $this->assertSame(SourceContext::RUNTIME_CLI, SourceContext::resolve()->runtime);
    }

    public function test_failed_scheduled_closure_cleans_up_after_laravel_failure_event(): void
    {
        $this->schedule()->call(static function (): void {
            SourceContextIntegrationRecorder::record('schedule_failure.handle');

            throw new RuntimeException('Scheduled integration probe failed.');
        })->everyMinute();

        $this->artisan('schedule:run')->assertExitCode(0);

        $this->assertSame([
            'schedule_failure.handle' => SourceContext::RUNTIME_SCHEDULE,
        ], SourceContextIntegrationRecorder::runtimes());
        $this->assertSame([
            ['event' => ScheduledTaskStarting::class, 'runtime' => SourceContext::RUNTIME_SCHEDULE],
            ['event' => ScheduledTaskFailed::class, 'runtime' => SourceContext::RUNTIME_CLI],
        ], $this->runtimeEvents);
        $this->assertSame(SourceContext::RUNTIME_CLI, SourceContext::resolve()->runtime);
    }

    public function test_scheduled_closure_returns_to_schedule_runtime_after_nested_sync_job(): void
    {
        $this->schedule()->call(static function (BusDispatcher $bus): void {
            SourceContextIntegrationRecorder::record('schedule.before_nested');

            $bus->dispatchSync(new SourceContextIntegrationJob('scheduled_job'));

            SourceContextIntegrationRecorder::record('schedule.after_nested');
        })->everyMinute();

        $this->artisan('schedule:run')->assertExitCode(0);

        $this->assertSame([
            'schedule.before_nested' => SourceContext::RUNTIME_SCHEDULE,
            'scheduled_job.handle'   => SourceContext::RUNTIME_QUEUE,
            'schedule.after_nested'  => SourceContext::RUNTIME_SCHEDULE,
        ], SourceContextIntegrationRecorder::runtimes());
        $this->assertSame([
            ['event' => ScheduledTaskStarting::class, 'runtime' => SourceContext::RUNTIME_SCHEDULE],
            ['event' => JobProcessing::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobProcessed::class, 'runtime' => SourceContext::RUNTIME_QUEUE],
            ['event' => JobAttempted::class, 'runtime' => SourceContext::RUNTIME_SCHEDULE],
            ['event' => ScheduledTaskFinished::class, 'runtime' => SourceContext::RUNTIME_CLI],
        ], $this->runtimeEvents);
        $this->assertSame(SourceContext::RUNTIME_CLI, SourceContext::resolve()->runtime);
    }

    public function test_http_kernel_request_resolves_http_runtime_in_cli_hosted_process(): void
    {
        $_SERVER['argv'] = ['artisan', 'octane:start'];

        Route::get('/_test/source-context/runtime', static fn () => response()->json([
            'running_in_console' => app()->runningInConsole(),
            'runtime'            => SourceContext::resolve()->runtime,
        ]));

        $this->getJson('/_test/source-context/runtime')
            ->assertOk()
            ->assertExactJson([
                'running_in_console' => true,
                'runtime'            => SourceContext::RUNTIME_HTTP,
            ]);
    }

    private function bus(): BusDispatcher
    {
        return $this->app->make(BusDispatcher::class);
    }

    private function schedule(): Schedule
    {
        return $this->app->make(Schedule::class);
    }

    private function listenForRuntimeEvents(): void
    {
        $eventClasses = [
            JobProcessing::class,
            JobProcessed::class,
            JobExceptionOccurred::class,
            JobFailed::class,
            JobAttempted::class,
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskFailed::class,
        ];

        foreach ($eventClasses as $eventClass) {
            $this->app['events']->listen($eventClass, function (object $event): void {
                $this->runtimeEvents[] = [
                    'event'   => $event::class,
                    'runtime' => SourceContext::resolve()->runtime,
                ];
            });
        }
    }
}

final class SourceContextIntegrationJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $probe,
        private readonly ?string $nested = null,
        private readonly bool $fails = false,
    ) {}

    public function handle(BusDispatcher $bus): void
    {
        SourceContextIntegrationRecorder::record("{$this->probe}.handle");

        if ($this->nested !== null) {
            $bus->dispatchSync(new self($this->nested));
            SourceContextIntegrationRecorder::record("{$this->probe}.after_nested");
        }

        if ($this->fails) {
            throw new RuntimeException("Integration probe [{$this->probe}] failed.");
        }
    }

    public function failed(?Throwable $exception): void
    {
        SourceContextIntegrationRecorder::record("{$this->probe}.failed");
    }
}

final class SourceContextIntegrationRecorder
{
    /** @var array<string, string> */
    private static array $runtimes = [];

    public static function record(string $point): void
    {
        self::$runtimes[$point] = SourceContext::resolve()->runtime;
    }

    /** @return array<string, string> */
    public static function runtimes(): array
    {
        return self::$runtimes;
    }

    public static function reset(): void
    {
        self::$runtimes = [];
    }
}
