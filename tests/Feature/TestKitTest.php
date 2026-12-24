<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use ReflectionClass;
use Tsitsishvili\ElasticAudit\Console\Install\ComposerRequire;
use Tsitsishvili\ElasticAudit\Console\Install\SecondRun;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\AuditSource;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\Contracts\HttpLogStoreContractTest;
use Tsitsishvili\ElasticAudit\Testing\FakeComposerRequire;
use Tsitsishvili\ElasticAudit\Testing\FakeSecondRun;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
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

    public function test_the_in_memory_stores_filter_and_list_by_source(): void
    {
        $billing = LogDataFactory::source(sourceApp: 'billing', sourceRuntime: 'queue');

        $sourceless = new AuditSource('orders-api', 'testing', $billing->execution);

        $http = new InMemoryHttpLogStore;
        $http->writeMany([LogDataFactory::http(), LogDataFactory::http(['source' => $billing]), LogDataFactory::http(['source' => $sourceless])]);

        $activity = new InMemoryActivityLogStore;
        $activity->writeMany([LogDataFactory::activity(), LogDataFactory::activity(['source' => $billing]), LogDataFactory::activity(['source' => $sourceless])]);

        foreach ([$http, $activity] as $store) {
            // The third record has no source: it is stored, and the lists below leave it out.
            $this->assertSame(3, $store->search([])['total']);
            $this->assertSame(1, $store->search(['source' => 'billing:queue'])['total']);
            $this->assertSame(1, $store->search(['source_app' => 'billing'])['total']);
            $this->assertSame(1, $store->search(['source_runtime' => 'queue'])['total']);

            $options = $store->filterOptions();

            $this->assertEqualsCanonicalizing(['orders:http', 'billing:queue'], $options['source_names']);
            $this->assertEqualsCanonicalizing(['orders', 'billing'], $options['source_apps']);
            $this->assertEqualsCanonicalizing(['http', 'queue'], $options['source_runtimes']);
        }
    }

    public function test_the_kit_contract_tests_are_abstract(): void
    {
        $this->assertTrue((new ReflectionClass(HttpLogStoreContractTest::class))->isAbstract());
    }

    public function test_the_kit_never_runs_composer_or_a_second_process(): void
    {
        $this->assertInstanceOf(FakeComposerRequire::class, $this->app->make(ComposerRequire::class));
        $this->assertInstanceOf(FakeSecondRun::class, $this->app->make(SecondRun::class));
    }
}
