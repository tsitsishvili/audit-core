<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\IntBackedProvider;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestProvider;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class HttpLogDataTest extends TestCase
{
    public function test_plain_strings_are_kept_as_given(): void
    {
        $data = LogDataFactory::http(['provider' => 'courier', 'eventType' => 'parcel_created']);

        $this->assertSame('courier', $data->provider);
        $this->assertSame('parcel_created', $data->eventType);
    }

    public function test_enum_cases_are_stored_as_their_values(): void
    {
        $data = LogDataFactory::http([
            'provider'  => TestProvider::Payment,
            'eventType' => TestEventType::PaymentCallback,
        ]);

        $this->assertSame('payment', $data->provider);
        $this->assertSame('payment_callback', $data->eventType);
    }

    public function test_an_integer_backed_case_is_stored_as_a_string(): void
    {
        $this->assertSame('1', LogDataFactory::http(['provider' => IntBackedProvider::Delivery])->provider);
    }

    public function test_the_record_holds_the_strings(): void
    {
        $record = HttpLogRecord::fromData(LogDataFactory::http(['provider' => 'courier', 'eventType' => 'parcel_created']));

        $this->assertSame('courier', $record['provider']);
        $this->assertSame('parcel_created', $record['event_type']);
    }

    /**
     * A worker has to unserialize the job, so a payload that named the application's enum
     * classes could not be read by a worker still on the code from before a case was added.
     */
    public function test_the_serialized_data_does_not_name_the_applications_enums(): void
    {
        $serialized = serialize(LogDataFactory::http([
            'provider'  => TestProvider::Payment,
            'eventType' => TestEventType::PaymentCallback,
        ]));

        $this->assertStringNotContainsString('TestProvider', $serialized);
        $this->assertStringNotContainsString('TestEventType', $serialized);

        $restored = unserialize($serialized);

        $this->assertInstanceOf(HttpLogData::class, $restored);
        $this->assertSame('payment', $restored->provider);
        $this->assertSame('payment_callback', $restored->eventType);
    }
}
