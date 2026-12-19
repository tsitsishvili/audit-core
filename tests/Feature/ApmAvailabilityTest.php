<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Http\Middleware\ApplicationMetricsMiddleware;
use Tsitsishvili\ElasticAudit\Jobs\LogMetricBatchJob;
use Tsitsishvili\ElasticAudit\Services\MetricsRecorder;
use Tsitsishvili\ElasticAudit\Support\Apm;
use Tsitsishvili\ElasticAudit\Support\TraceContext;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

/** Metrics are enabled and the driver is `database`, for which no metrics store is registered. */
class ApmAvailabilityTest extends TestCase
{
    public function test_apm_is_unavailable_without_a_store_for_the_driver(): void
    {
        $this->assertFalse(Apm::available());
    }

    public function test_apm_is_available_with_a_registered_store(): void
    {
        $this->useInMemoryMetricsStore();

        $this->assertTrue(Apm::available());

        config(['elastic_audit_metrics.enabled' => false]);
        $this->assertFalse(Apm::available());
    }

    public function test_no_middleware_or_listeners_are_registered(): void
    {
        $this->assertNotContains(ApplicationMetricsMiddleware::class, $this->app->make(Kernel::class)->getGlobalMiddleware());

        Queue::fake();
        Bus::fake();
        Route::get('/apm-off', fn () => response()->json(['ok' => true]));

        $this->get('/apm-off')->assertOk();

        Bus::assertNotDispatched(LogMetricBatchJob::class);
        Queue::assertNotPushed(LogMetricBatchJob::class);
    }

    public function test_no_trace_is_started_or_propagated(): void
    {
        $this->assertNull(TraceContext::active());

        Http::fake();
        Http::get('https://provider.example.test/ping');
        Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('traceparent'));

        $this->assertArrayNotHasKey('elastic_audit_trace', $this->payloadFor(new ApmProbeJob));
    }

    public function test_the_recorder_records_nothing(): void
    {
        Bus::fake();
        $recorder = $this->app->make(MetricsRecorder::class);

        $this->assertFalse($recorder->enabled());
        $this->assertNull($recorder->begin('http', MetricData::TYPE_HTTP_SERVER, 'GET /'));

        Bus::assertNotDispatched(LogMetricBatchJob::class);
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('elastic_audit_metrics.enabled', true);
        $app['config']->set('elastic_audit_metrics.driver', 'database');
    }

    /** @return array<string, mixed> */
    private function payloadFor(object $job): array
    {
        $queue = new class extends SyncQueue
        {
            /** @return array<string, mixed> */
            public function payloadFor(object $job): array
            {
                return $this->createPayloadArray($job, 'default');
            }
        };
        $queue->setContainer($this->app);

        return $queue->payloadFor($job);
    }
}

final class ApmProbeJob
{
    public function handle(): void {}
}
