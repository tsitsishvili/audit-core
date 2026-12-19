<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use Illuminate\Support\Facades\Event;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\Events\AuditOperationFailed;
use Tsitsishvili\ElasticAudit\Facades\ActivityLog;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class QueuedJobEncryptionTest extends TestCase
{
    public function test_capture_without_an_app_key_drops_the_event_and_reports_it(): void
    {
        config(['app.key' => '', 'activity_logs.enabled' => true]);
        $this->app->forgetInstance('encrypter');
        Event::fake([AuditOperationFailed::class]);

        ActivityLog::record(
            action: 'order.created',
            context: ActivityLogContext::forActor(actorType: 'user', actorId: 1, entityType: 'order', entityId: '1'),
        );

        Event::assertDispatched(
            AuditOperationFailed::class,
            fn (AuditOperationFailed $event): bool => $event->stage === AuditOperationFailed::STAGE_CAPTURE,
        );
    }
}
