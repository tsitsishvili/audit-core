<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Storage;

use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\UnknownStoreDriver;
use Tsitsishvili\ElasticAudit\Testing\InMemoryMetricsStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryProfileStore;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

final class AuditStoresMetricsTest extends TestCase
{
    public function test_profiles_follow_the_metrics_driver(): void
    {
        $metrics  = new InMemoryMetricsStore;
        $profiles = new InMemoryProfileStore;
        $stores   = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::METRICS, 'memory', fn () => $metrics);
        $stores->extend(AuditStores::PROFILES, 'memory', fn () => $profiles);
        config(['elastic_audit_metrics.driver' => 'memory']);

        $this->assertSame('memory', $stores->driver(AuditStores::PROFILES));
        $this->assertSame($metrics, $stores->metrics());
        $this->assertSame($profiles, $stores->profiles());
    }

    public function test_the_metrics_driver_defaults_to_elasticsearch(): void
    {
        config(['elastic_audit_metrics.driver' => null]);

        $this->assertSame('elasticsearch', $this->app->make(AuditStores::class)->driver(AuditStores::METRICS));
        $this->assertSame('elasticsearch', $this->app->make(AuditStores::class)->driver(AuditStores::PROFILES));
    }

    public function test_an_unregistered_metrics_driver_throws(): void
    {
        config(['elastic_audit_metrics.driver' => 'database']);

        $this->expectException(UnknownStoreDriver::class);

        $this->app->make(MetricsStore::class);
    }

    public function test_the_container_resolves_the_metrics_store_through_the_registry(): void
    {
        $metrics  = new InMemoryMetricsStore;
        $profiles = new InMemoryProfileStore;
        $stores   = $this->app->make(AuditStores::class);
        $stores->extend(AuditStores::METRICS, 'memory', fn () => $metrics);
        $stores->extend(AuditStores::PROFILES, 'memory', fn () => $profiles);
        config(['elastic_audit_metrics.driver' => 'memory']);

        $this->assertSame($metrics, $this->app->make(MetricsStore::class));
        $this->assertSame($profiles, $this->app->make(ProfileStore::class));
    }
}
