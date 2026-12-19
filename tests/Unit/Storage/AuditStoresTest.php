<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Storage;

use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\UnknownStoreDriver;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

final class AuditStoresTest extends TestCase
{
    public function test_resolves_an_extended_driver(): void
    {
        $fake   = new InMemoryHttpLogStore;
        $stores = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::HTTP, 'memory', fn () => $fake);
        config(['http_logs.driver' => 'memory']);

        $this->assertTrue($stores->has(AuditStores::HTTP, 'memory'));
        $this->assertContains('memory', $stores->drivers(AuditStores::HTTP));
        $this->assertSame($fake, $this->app->make(HttpLogStore::class));
    }

    public function test_unknown_driver_throws_when_used_not_when_booting(): void
    {
        config(['http_logs.driver' => 'nope']);

        $this->expectException(UnknownStoreDriver::class);
        $this->expectExceptionMessage('HTTP logs use the [nope] storage driver, which no installed package provides.');

        $this->app->make(HttpLogStore::class);
    }

    public function test_unknown_activity_driver_message(): void
    {
        config(['activity_logs.driver' => 'nope']);

        $this->expectException(UnknownStoreDriver::class);
        $this->expectExceptionMessage('Activity logs use the [nope] storage driver, which no installed package provides.');

        $this->app->make(ActivityLogStore::class);
    }
}
