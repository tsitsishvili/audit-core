<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use ReflectionClass;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\Contracts\HttpLogStoreContractTest;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

final class TestKitTest extends TestCase
{
    public function test_the_kit_boots_core_with_in_memory_stores(): void
    {
        $this->app->make(AuditStores::class)->extend(AuditStores::HTTP, 'memory', fn () => new InMemoryHttpLogStore);
        config(['http_logs.driver' => 'memory']);

        $data  = LogDataFactory::http();
        $store = $this->app->make(HttpLogStore::class);
        $store->write($data);

        $found = $store->find($data->eventId);

        $this->assertNotNull($found);
        $this->assertSame($data->eventId, $found['event_id']);
    }

    public function test_the_kit_contract_tests_are_abstract(): void
    {
        $this->assertTrue((new ReflectionClass(HttpLogStoreContractTest::class))->isAbstract());
    }
}
