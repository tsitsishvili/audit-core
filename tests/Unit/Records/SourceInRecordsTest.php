<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Records;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tsitsishvili\ElasticAudit\DataTransferObjects\AuditSource;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ExecutionOrigin;
use Tsitsishvili\ElasticAudit\Records\ActivityLogRecord;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class SourceInRecordsTest extends TestCase
{
    /**
     * Each case builds an event from overrides, and its record from the event.
     *
     * @return array<string, array{Closure, Closure}>
     */
    public static function records(): array
    {
        return [
            'HTTP'     => [LogDataFactory::http(...), HttpLogRecord::fromData(...)],
            'activity' => [LogDataFactory::activity(...), ActivityLogRecord::fromData(...)],
        ];
    }

    #[DataProvider('records')]
    public function test_the_record_holds_the_source(Closure $data, Closure $toRecord): void
    {
        $record = $toRecord($data(['source' => LogDataFactory::source(sourceApp: 'api', sourceRuntime: 'queue')]));

        $this->assertSame(['app' => 'api', 'runtime' => 'queue', 'name' => 'api:queue'], $record['source']);
        $this->assertSame('orders-api', $record['service']['name']);
        $this->assertSame('http', $record['execution']['type']);

        $keys = array_keys($record);
        $this->assertSame('source', $keys[array_search('execution', $keys, true) + 1]);
    }

    #[DataProvider('records')]
    public function test_a_source_without_an_app_is_named_by_its_runtime(Closure $data, Closure $toRecord): void
    {
        $record = $toRecord($data(['source' => LogDataFactory::source(sourceApp: null, sourceRuntime: 'cli')]));

        $this->assertSame(['app' => null, 'runtime' => 'cli', 'name' => 'cli'], $record['source']);
    }

    #[DataProvider('records')]
    public function test_a_source_queued_before_the_source_fields_writes_nulls(Closure $data, Closure $toRecord): void
    {
        // A job serialized by 1.3 unserializes with the three source properties uninitialized.
        $source = $this->withProperties(AuditSource::class, [
            'serviceName'        => 'orders-api',
            'serviceEnvironment' => 'testing',
            'execution'          => new ExecutionOrigin('http'),
        ]);

        $record = $toRecord($data(['source' => $source]));

        $this->assertSame(['app' => null, 'runtime' => null, 'name' => null], $record['source']);
        $this->assertSame('orders-api', $record['service']['name']);
    }

    #[DataProvider('records')]
    public function test_an_event_without_any_source_writes_nulls(Closure $data, Closure $toRecord): void
    {
        $event      = $data([]);
        $properties = get_object_vars($event);
        unset($properties['source']);

        $record = $toRecord($this->withProperties($event::class, $properties));

        $this->assertSame(['app' => null, 'runtime' => null, 'name' => null], $record['source']);
    }

    /**
     * An object as unserialization would leave it: the constructor never runs and
     * any property not given stays uninitialized.
     *
     * @param  class-string  $class
     * @param  array<string, mixed>  $properties
     */
    private function withProperties(string $class, array $properties): object
    {
        $reflection = new ReflectionClass($class);
        $object     = $reflection->newInstanceWithoutConstructor();

        foreach ($properties as $name => $value) {
            $reflection->getProperty($name)->setValue($object, $value);
        }

        return $object;
    }
}
