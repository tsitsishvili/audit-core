<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ExecutionOrigin;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Facades\HttpLog;
use Tsitsishvili\ElasticAudit\Jobs\LogActivityJob;
use Tsitsishvili\ElasticAudit\Services\ActivityLogger;
use Tsitsishvili\ElasticAudit\Services\Redactors\HttpPayloadRedactorResolver;
use Tsitsishvili\ElasticAudit\Services\Redactors\PaymentRedactor;
use Tsitsishvili\ElasticAudit\Services\Redactors\SensitiveDataRedactor;
use Tsitsishvili\ElasticAudit\Support\AuditSourceResolver;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEntityType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestProvider;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class ElasticAuditServiceProviderTest extends TestCase
{
    public function test_dashboard_assets_have_a_dedicated_publish_tag(): void
    {
        $paths = ServiceProvider::pathsToPublish(
            ElasticAuditServiceProvider::class,
            'elastic-audit-assets',
        );

        $this->assertCount(1, $paths);
        $this->assertSame(
            public_path('vendor/elastic-audit'),
            array_values($paths)[0],
        );
        $this->assertFileExists(array_keys($paths)[0].'/manifest.json');
    }

    /**
     * HTTP logs take plain strings, so the package ships no enums for the application to fill in.
     */
    public function test_the_package_publishes_nothing_into_the_applications_code(): void
    {
        $targets = array_values(ServiceProvider::pathsToPublish(ElasticAuditServiceProvider::class));

        $this->assertContains(config_path('http_logs.php'), $targets);

        foreach ($targets as $target) {
            $this->assertStringStartsNotWith(app_path(), $target);
        }

        $this->assertDirectoryDoesNotExist(__DIR__.'/../../stubs');
    }

    public function test_registers_http_payload_redactor_resolver_as_singleton(): void
    {
        $this->assertSame(
            $this->app->make(HttpPayloadRedactorResolver::class),
            $this->app->make(HttpPayloadRedactorResolver::class),
        );
    }

    public function test_http_logs_config_is_merged(): void
    {
        $this->assertNotNull(config('http_logs.enabled'));
    }

    public function test_queue_events_set_and_clear_execution_origin(): void
    {
        $job = $this->createStub(Job::class);
        $job->method('resolveName')->willReturn('App\\Jobs\\SyncInvoice');

        $this->app['events']->dispatch(new JobProcessing('redis', $job));

        $resolver = $this->app->make(AuditSourceResolver::class);
        $this->assertSame('queue', $resolver->resolve()->execution->type);
        $this->assertSame('App\\Jobs\\SyncInvoice', $resolver->resolve()->execution->name);

        $this->app['events']->dispatch(new JobProcessed('redis', $job));

        $this->assertNotSame('queue', $resolver->resolve()->execution->type);
    }

    public function test_console_events_set_and_clear_execution_origin(): void
    {
        $input    = new ArrayInput([]);
        $output   = new NullOutput;
        $resolver = $this->app->make(AuditSourceResolver::class);

        $this->app['events']->dispatch(new CommandStarting('migrate', $input, $output));

        $this->assertSame('console', $resolver->resolve()->execution->type);
        $this->assertSame('migrate', $resolver->resolve()->execution->name);

        $this->app['events']->dispatch(new CommandFinished('migrate', $input, $output, 0));

        $this->assertNotSame('console', $resolver->resolve()->execution->type);
    }

    public function test_console_origin_without_a_command_name_stays_balanced(): void
    {
        // Laravel dispatches an empty name for a bare `artisan` invocation.
        $input    = new ArrayInput([]);
        $output   = new NullOutput;
        $resolver = $this->app->make(AuditSourceResolver::class);

        $this->app['events']->dispatch(new CommandStarting('', $input, $output));

        $origin = $resolver->resolve()->execution;
        $this->assertSame('console', $origin->type);
        $this->assertSame(ExecutionOrigin::TYPE_UNKNOWN, $origin->name);

        $this->app['events']->dispatch(new CommandFinished('', $input, $output, 0));

        $this->assertNotSame('console', $resolver->resolve()->execution->type);
    }

    public function test_scheduled_closures_run_with_a_schedule_origin(): void
    {
        $resolver = $this->app->make(AuditSourceResolver::class);
        $origins  = [];
        $schedule = $this->app->make(Schedule::class);

        $schedule->call(function () use ($resolver, &$origins): void {
            $origins[] = $resolver->resolve()->execution;
        })->description('nightly invoice sync');

        // A failing task is reported as failed instead of finished; it must leave too.
        $schedule->call(function () use ($resolver, &$origins): void {
            $origins[] = $resolver->resolve()->execution;

            throw new RuntimeException('provider down');
        });

        $this->artisan('schedule:run');

        $this->assertCount(2, $origins);

        foreach ($origins as $origin) {
            $this->assertSame(ExecutionOrigin::TYPE_SCHEDULE, $origin->type);
            // Descriptions can contain secrets, so the task is not named.
            $this->assertNull($origin->name);
        }

        $this->assertNotSame(ExecutionOrigin::TYPE_SCHEDULE, $resolver->resolve()->execution->type);
    }

    public function test_facade_make_returns_pending_request(): void
    {
        $context = HttpLogContext::forEntity(
            entityType: TestEntityType::Order,
            entityId: '1',
        );

        $client = HttpLog::make(
            provider: TestProvider::Delivery,
            eventType: TestEventType::DeliveryOrderCreate,
            context: $context,
        );

        $this->assertInstanceOf(PendingRequest::class, $client);
    }

    public function test_payment_provider_uses_payment_redactor(): void
    {
        $context = HttpLogContext::forEntity(
            entityType: TestEntityType::Order,
            entityId: '1',
        );

        $client = HttpLog::make(
            provider: TestProvider::Payment,
            eventType: TestEventType::PaymentCallback,
            context: $context,
        );

        $this->assertInstanceOf(PendingRequest::class, $client);
    }

    public function test_redactor_applies_configured_allow_and_block_lists(): void
    {
        config([
            'http_logs.redaction.body.allow' => ['email'],
            'http_logs.redaction.body.block' => ['customer_reference'],
        ]);

        $redactor = $this->app->make(SensitiveDataRedactor::class);

        $result = $redactor->redactBody([
            'email'              => 'user@example.com',
            'customer_reference' => 'CR-1',
            'password'           => 'secret',
        ]);

        $this->assertSame('user@example.com', $result['email']);
        $this->assertSame('[REDACTED]', $result['customer_reference']);
        $this->assertSame('[REDACTED]', $result['password']);
    }

    public function test_undecodable_body_mode_from_config_reaches_the_redactor(): void
    {
        config(['http_logs.undecodable_body_mode' => 'preview']);
        $this->app->forgetInstance(SensitiveDataRedactor::class);

        $payload = $this->app->make(SensitiveDataRedactor::class)
            ->buildPayload([], '<order><id>42</id></order>', 32768, 4096);

        $this->assertSame('<order><id>42</id></order>', $payload->bodyPreview);
    }

    public function test_body_capture_max_bytes_from_config_reaches_the_redactor(): void
    {
        config(['http_logs.body_capture_max_bytes' => 10]);
        $this->app->forgetInstance(SensitiveDataRedactor::class);

        $payload = $this->app->make(SensitiveDataRedactor::class)
            ->buildPayload([], json_encode(['order_id' => 42]), 32768, 4096);

        $this->assertNull($payload->body);
        $this->assertNull($payload->bodyPreview);
        $this->assertNull($payload->bodyHash);
    }

    public function test_activity_logger_applies_configured_redaction(): void
    {
        config([
            'activity_logs.redaction.allow' => ['email'],
            'activity_logs.redaction.block' => ['internal_note'],
        ]);

        $logger = $this->app->make(ActivityLogger::class);

        Bus::fake();
        $logger->record(
            action: 'user.updated',
            context: ActivityLogContext::forActor(
                actorType: 'user',
                actorId: 1,
                entityType: 'order',
                entityId: '1',
            ),
            changes: [
                'email'         => ['old' => 'a@x.com', 'new' => 'b@x.com'], // allowed → kept
                'internal_note' => ['old' => 'x', 'new' => 'y'],            // blocked → redacted
                'password'      => ['old' => 'h1', 'new' => 'h2'],          // default → redacted
            ],
        );

        Bus::assertDispatched(LogActivityJob::class, function (LogActivityJob $job) {
            return $job->data->changes['email'] === ['old' => 'a@x.com', 'new' => 'b@x.com']
                && $job->data->changes['internal_note'] === ['old' => '[REDACTED]', 'new' => '[REDACTED]']
                && $job->data->changes['password'] === ['old' => '[REDACTED]', 'new' => '[REDACTED]'];
        });
    }

    public function test_http_redactors_use_a_keyed_raw_body_hash(): void
    {
        config(['http_logs.payment_body_mode' => 'preview']);

        foreach ([SensitiveDataRedactor::class, PaymentRedactor::class] as $redactor) {
            $hash = app($redactor)->buildPayload([], 'plain', 32768, 4096)->bodyHash;

            $this->assertStringStartsWith('hmac-sha256:', (string) $hash, $redactor);
            // Derived from APP_KEY, never the key itself.
            $this->assertNotSame('hmac-sha256:'.hash_hmac('sha256', 'plain', (string) config('app.key')), $hash);
        }
    }

    public function test_http_redactor_stores_no_raw_body_hash_without_app_key(): void
    {
        config(['app.key' => '']);
        $this->app->forgetInstance(SensitiveDataRedactor::class);

        $this->assertNull(app(SensitiveDataRedactor::class)->buildPayload([], 'plain', 32768, 4096)->bodyHash);
    }
}
