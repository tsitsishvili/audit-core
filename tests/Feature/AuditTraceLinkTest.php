<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\Enums\HttpDirection;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEntityType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestProvider;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class AuditTraceLinkTest extends TestCase
{
    public function test_audit_data_has_no_trace_when_metrics_are_disabled(): void
    {
        config(['elastic_audit_metrics.enabled' => false]);

        $this->assertNull($this->httpLogData()->traceId);
        $this->assertNull(ActivityLogData::make('order.updated', ActivityLogContext::forActor(
            actorType: 'user',
            actorId: 1,
            entityType: 'order',
            entityId: '1',
        ))->traceId);
    }

    public function test_http_log_timestamp_has_milliseconds(): void
    {
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/',
            $this->httpLogData()->timestamp,
        );
    }

    public function test_activity_log_timestamp_has_milliseconds(): void
    {
        $data = ActivityLogData::make('order.updated', ActivityLogContext::forActor(
            actorType: 'user',
            actorId: 1,
            entityType: 'order',
            entityId: '1',
        ));

        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/',
            $data->timestamp,
        );
    }

    private function httpLogData(): HttpLogData
    {
        $empty = new RedactedHttpPayload([], null, null, null, false);

        return HttpLogData::make(
            provider: TestProvider::Delivery,
            eventType: TestEventType::DeliveryOrderCreate,
            direction: HttpDirection::Outgoing,
            httpMethod: 'POST',
            httpUrl: 'https://delivery.example/orders',
            latencyMs: 10,
            context: HttpLogContext::forEntity(entityType: TestEntityType::Order, entityId: '1'),
            request: $empty,
            response: $empty,
        );
    }
}
