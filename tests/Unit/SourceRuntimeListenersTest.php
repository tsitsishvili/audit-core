<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Support\SourceContext;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class SourceRuntimeListenersTest extends TestCase
{
    /** @var array<int, string>|null */
    private ?array $originalArgv = null;

    protected function setUp(): void
    {
        parent::setUp();

        SourceContext::flush();
        $this->originalArgv = $_SERVER['argv'] ?? null;
        $_SERVER['argv']    = ['artisan', 'octane:start'];
        $this->app->instance('request', Request::create('https://api.example/orders', 'GET'));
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

    public function test_successful_job_scope_ends_on_job_attempted(): void
    {
        $job = $this->createStub(QueueJob::class);

        $this->dispatch(new JobProcessing('sync', $job));
        $this->assertRuntime('queue');

        $this->dispatch(new JobProcessed('sync', $job));
        $this->assertRuntime('queue');

        $this->dispatch(new JobAttempted('sync', $job));
        $this->assertRuntime('http');
    }

    public function test_failed_nested_job_leaves_only_its_own_queue_scope(): void
    {
        $outerJob = $this->createStub(QueueJob::class);
        $innerJob = $this->createStub(QueueJob::class);
        $failure  = new RuntimeException('boom');

        $this->dispatch(new JobProcessing('sync', $outerJob));
        $this->dispatch(new JobProcessing('sync', $innerJob));

        // A terminal worker failure emits both events before JobAttempted.
        $this->dispatch(new JobFailed('sync', $innerJob, $failure));
        $this->dispatch(new JobExceptionOccurred('sync', $innerJob, $failure));
        $this->dispatch(new JobAttempted('sync', $innerJob));

        $this->assertRuntime('queue');

        $this->dispatch(new JobProcessed('sync', $outerJob));
        $this->dispatch(new JobAttempted('sync', $outerJob));

        $this->assertRuntime('http');
    }

    public function test_unmatched_and_duplicate_job_events_do_not_change_an_active_queue_scope(): void
    {
        $activeJob    = $this->createStub(QueueJob::class);
        $unmatchedJob = $this->createStub(QueueJob::class);

        $this->dispatch(new JobProcessing('sync', $activeJob));
        $this->dispatch(new JobProcessing('sync', $activeJob));
        $this->dispatch(new JobAttempted('sync', $unmatchedJob));

        $this->assertRuntime('queue');

        $this->dispatch(new JobAttempted('sync', $activeJob));
        $this->dispatch(new JobAttempted('sync', $activeJob));

        $this->assertRuntime('http');
    }

    public function test_a_sync_job_scope_ends_on_job_processed_without_job_attempted(): void
    {
        $job = $this->syncJob();

        $this->dispatch(new JobProcessing('sync', $job));
        $this->assertRuntime('queue');

        $this->dispatch(new JobProcessed('sync', $job));
        $this->assertRuntime('http');
    }

    public function test_a_failed_sync_job_scope_ends_on_job_failed_without_job_attempted(): void
    {
        $job     = $this->syncJob();
        $failure = new RuntimeException('boom');

        $this->dispatch(new JobProcessing('sync', $job));
        $this->dispatch(new JobExceptionOccurred('sync', $job, $failure));
        $this->assertRuntime('queue');

        $this->dispatch(new JobFailed('sync', $job, $failure));
        $this->assertRuntime('http');
    }

    public function test_a_sync_job_that_is_processed_and_attempted_leaves_once(): void
    {
        $outerJob = $this->syncJob();
        $innerJob = $this->syncJob();

        $this->dispatch(new JobProcessing('sync', $outerJob));
        $this->dispatch(new JobProcessing('sync', $innerJob));
        $this->dispatch(new JobProcessed('sync', $innerJob));
        $this->dispatch(new JobAttempted('sync', $innerJob));

        $this->assertRuntime('queue');

        $this->dispatch(new JobProcessed('sync', $outerJob));
        $this->assertRuntime('http');
    }

    public function test_a_worker_job_scope_does_not_end_on_job_processed_or_job_failed(): void
    {
        $job = $this->createStub(QueueJob::class);

        $this->dispatch(new JobProcessing('redis', $job));
        $this->dispatch(new JobProcessed('redis', $job));
        $this->assertRuntime('queue');

        $this->dispatch(new JobFailed('redis', $job, new RuntimeException('boom')));
        $this->assertRuntime('queue');

        $this->dispatch(new JobAttempted('redis', $job));
        $this->assertRuntime('http');
    }

    public function test_finished_then_failed_schedule_events_leave_once(): void
    {
        $outerTask = $this->createStub(ScheduledEvent::class);
        $innerTask = $this->createStub(ScheduledEvent::class);

        $this->dispatch(new ScheduledTaskStarting($outerTask));
        $this->dispatch(new ScheduledTaskStarting($innerTask));
        $this->dispatch(new ScheduledTaskFinished($innerTask, 0.1));
        $this->dispatch(new ScheduledTaskFailed($innerTask, new RuntimeException('exit code 1')));

        $this->assertRuntime('schedule');

        $this->dispatch(new ScheduledTaskFinished($outerTask, 0.2));
        $this->assertRuntime('http');
    }

    public function test_skipped_task_without_a_start_does_not_leave_an_active_schedule_scope(): void
    {
        $activeTask  = $this->createStub(ScheduledEvent::class);
        $skippedTask = $this->createStub(ScheduledEvent::class);

        $this->dispatch(new ScheduledTaskStarting($activeTask));
        $this->dispatch(new ScheduledTaskSkipped($skippedTask));

        $this->assertRuntime('schedule');

        $this->dispatch(new ScheduledTaskFinished($activeTask, 0.1));
        $this->assertRuntime('http');
    }

    public function test_duplicate_start_for_the_same_task_is_idempotent(): void
    {
        $task = $this->createStub(ScheduledEvent::class);

        $this->dispatch(new ScheduledTaskStarting($task));
        $this->dispatch(new ScheduledTaskStarting($task));
        $this->dispatch(new ScheduledTaskFinished($task, 0.1));

        $this->assertRuntime('http');
    }

    private function syncJob(): SyncJob
    {
        return new SyncJob($this->app, '{}', 'sync', 'sync');
    }

    private function dispatch(object $event): void
    {
        $this->app['events']->dispatch($event);
    }

    private function assertRuntime(string $runtime): void
    {
        $this->assertSame($runtime, SourceContext::resolve()->runtime);
    }
}
