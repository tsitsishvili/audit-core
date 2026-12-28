<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Jobs;

use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Events\AuditOperationFailed;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityBatchJob;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Jobs\LogHttpRequestBatchJob;
use Tsitsishvili\ElasticAudit\Jobs\LogHttpRequestJob;
use Tsitsishvili\ElasticAudit\Jobs\LogMetricBatchJob;
use Tsitsishvili\ElasticAudit\Jobs\LogProfileJob;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestProvider;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryMetricsStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryProfileStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class StoreWritingJobsTest extends TestCase
{
    public function test_http_job_writes_through_the_configured_store(): void
    {
        $fake = $this->fakeHttpStore();
        $data = LogDataFactory::http();

        LogHttpRequestJob::dispatchSync($data);

        $this->assertArrayHasKey($data->eventId, $fake->records);
    }

    public function test_activity_job_writes_through_the_configured_store(): void
    {
        $fake = $this->fakeActivityStore();
        $data = LogDataFactory::activity();

        LogActivityJob::dispatchSync($data);

        $this->assertArrayHasKey($data->eventId, $fake->records);
    }

    public function test_batch_jobs_write_many(): void
    {
        $http     = $this->fakeHttpStore();
        $activity = $this->fakeActivityStore();

        $httpItems     = [LogDataFactory::http(['eventId' => 'http-1']), LogDataFactory::http(['eventId' => 'http-2'])];
        $activityItems = [LogDataFactory::activity(['eventId' => 'act-1']), LogDataFactory::activity(['eventId' => 'act-2'])];

        LogHttpRequestBatchJob::dispatchSync($httpItems);
        LogActivityBatchJob::dispatchSync($activityItems);

        $this->assertSame(['http-1', 'http-2'], array_keys($http->records));
        $this->assertSame(['act-1', 'act-2'], array_keys($activity->records));
    }

    public function test_jobs_serialized_by_v6_still_run(): void
    {
        // The v6 payloads name the enums by their old test-suite class names; they now live in the kit.
        foreach ([
            'Tsitsishvili\ElasticAudit\Tests\Fixtures\TestProvider'  => TestProvider::class,
            'Tsitsishvili\ElasticAudit\Tests\Fixtures\TestEventType' => TestEventType::class,
        ] as $old => $kit) {
            if (! class_exists($old, false)) {
                class_alias($kit, $old);
            }
        }

        $http     = $this->fakeHttpStore();
        $activity = $this->fakeActivityStore();

        $httpJob     = unserialize(file_get_contents(__DIR__.'/../../Fixtures/v6/http-job.txt'));
        $activityJob = unserialize(file_get_contents(__DIR__.'/../../Fixtures/v6/activity-job.txt'));

        $this->assertInstanceOf(LogHttpRequestJob::class, $httpJob);
        $this->assertInstanceOf(LogActivityJob::class, $activityJob);

        app()->call([$httpJob, 'handle']);
        app()->call([$activityJob, 'handle']);

        $this->assertArrayHasKey($httpJob->data->eventId, $http->records);
        $this->assertArrayHasKey($activityJob->data->eventId, $activity->records);

        // Those payloads carry the provider and the event type as enum cases; the data now holds their values.
        $this->assertSame('delivery', $httpJob->data->provider);
        $this->assertSame('delivery_order_create', $httpJob->data->eventType);
        $this->assertSame('delivery', $http->records[$httpJob->data->eventId]['provider']);
    }

    public function test_the_metric_batch_job_writes_through_the_metrics_store(): void
    {
        $fake  = $this->fakeMetricsStore();
        $items = [LogDataFactory::metric(['eventId' => 'metric-1']), LogDataFactory::metric(['eventId' => 'metric-2'])];

        LogMetricBatchJob::dispatchSync($items);

        $this->assertEquals($items, $fake->written);
    }

    public function test_the_profile_job_writes_through_the_profile_store(): void
    {
        $fake    = $this->fakeProfileStore();
        $profile = LogDataFactory::profile();

        LogProfileJob::dispatchSync($profile);

        $this->assertEquals([$profile], $fake->written);
    }

    public function test_a_metric_batch_job_serialized_before_the_upgrade_still_runs(): void
    {
        $fake = $this->fakeMetricsStore();

        $job = unserialize(file_get_contents(__DIR__.'/../../Fixtures/v6/metric-batch-job.txt'));

        $this->assertInstanceOf(LogMetricBatchJob::class, $job);

        app()->call([$job, 'handle']);

        $this->assertCount(1, $fake->written);
        $this->assertSame($job->items[0]->eventId, $fake->written[0]->eventId);
    }

    public function test_failure_listener_registered_by_class_name_still_fires(): void
    {
        $failing = $this->createStub(HttpLogStore::class);
        $failing->method('write')->willThrowException(new RuntimeException('store down'));

        app(AuditStores::class)->extend(AuditStores::HTTP, 'failing', fn () => $failing);
        config(['http_logs.driver' => 'failing']);

        $received = [];
        Event::listen(AuditOperationFailed::class, function (AuditOperationFailed $event) use (&$received): void {
            $received[] = $event;
        });

        $job = new LogHttpRequestJob(LogDataFactory::http());

        try {
            app()->call([$job, 'handle']);
            $this->fail('The store failure should propagate from handle().');
        } catch (RuntimeException $e) {
            $job->failed($e);
        }

        $this->assertCount(1, $received);
        $this->assertSame(AuditOperationFailed::SUBSYSTEM_HTTP, $received[0]->subsystem);
    }

    private function fakeHttpStore(): InMemoryHttpLogStore
    {
        $fake = new InMemoryHttpLogStore;
        app(AuditStores::class)->extend(AuditStores::HTTP, 'memory', fn () => $fake);
        config(['http_logs.driver' => 'memory']);

        return $fake;
    }

    private function fakeActivityStore(): InMemoryActivityLogStore
    {
        $fake = new InMemoryActivityLogStore;
        app(AuditStores::class)->extend(AuditStores::ACTIVITY, 'memory', fn () => $fake);
        config(['activity_logs.driver' => 'memory']);

        return $fake;
    }

    private function fakeMetricsStore(): InMemoryMetricsStore
    {
        $fake = new InMemoryMetricsStore;
        app(AuditStores::class)->extend(AuditStores::METRICS, 'memory', fn () => $fake);
        config(['elastic_audit_metrics.driver' => 'memory']);

        return $fake;
    }

    private function fakeProfileStore(): InMemoryProfileStore
    {
        $fake = new InMemoryProfileStore;
        app(AuditStores::class)->extend(AuditStores::PROFILES, 'memory', fn () => $fake);
        config(['elastic_audit_metrics.driver' => 'memory']);

        return $fake;
    }
}
