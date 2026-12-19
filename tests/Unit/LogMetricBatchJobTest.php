<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Events\AuditOperationFailed;
use Tsitsishvili\ElasticAudit\Jobs\LogMetricBatchJob;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryMetricsStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class LogMetricBatchJobTest extends TestCase
{
    public function test_handle_writes_individual_metrics_and_uses_queue_options(): void
    {
        config([
            'elastic_audit_metrics.queue'             => 'telemetry',
            'elastic_audit_metrics.job.tries'         => 5,
            'elastic_audit_metrics.job.backoff'       => [1, 5],
            'elastic_audit_metrics.job.batch_timeout' => 20,
        ]);
        $store = new InMemoryMetricsStore;
        app(AuditStores::class)->extend(AuditStores::METRICS, 'memory', fn () => $store);
        config(['elastic_audit_metrics.driver' => 'memory']);
        $items = [LogDataFactory::metric(), LogDataFactory::metric()];

        $job = new LogMetricBatchJob($items);
        $job->handle($store);

        $this->assertSame($items, $store->written);
        $this->assertSame('telemetry', $job->queue);
        $this->assertSame(5, $job->tries);
        $this->assertSame([1, 5], $job->backoff);
        $this->assertSame(20, $job->timeout);
        $this->assertFalse($job->afterCommit);
    }

    public function test_terminal_failure_emits_sanitized_observability_event(): void
    {
        Event::fake([AuditOperationFailed::class]);

        (new LogMetricBatchJob([LogDataFactory::metric()]))->failed(new RuntimeException('metrics index failed'));

        Event::assertDispatched(
            AuditOperationFailed::class,
            fn (AuditOperationFailed $event): bool => $event->subsystem === AuditOperationFailed::SUBSYSTEM_METRICS
                && $event->stage === AuditOperationFailed::STAGE_INDEXING
                && $event->context === ['event_count' => 1],
        );
    }
}
