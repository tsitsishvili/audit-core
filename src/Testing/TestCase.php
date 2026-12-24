<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing;

use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Tsitsishvili\ElasticAudit\Console\Install\ComposerRequire;
use Tsitsishvili\ElasticAudit\Console\Install\SecondRun;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\SourceContext;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEntityType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestProvider;

abstract class TestCase extends OrchestraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The declared runtime and the job and task depth are static state.
        SourceContext::flush();
    }

    protected function tearDown(): void
    {
        SourceContext::flush();

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [ElasticAuditServiceProvider::class, ...static::driverProviders()];
    }

    /**
     * The service providers of the storage driver under test, registered after core's own.
     *
     * @return list<class-string>
     */
    protected static function driverProviders(): array
    {
        return [];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('http_logs.enums.provider', TestProvider::class);
        $app['config']->set('http_logs.enums.event_type', TestEventType::class);
        $app['config']->set('http_logs.enums.entity_type', TestEntityType::class);
        $app['config']->set('http_logs.enums.entity_type_default', 'none');
        $app['config']->set('http_logs.payment_provider_values', [TestProvider::Payment->value]);
        $app['config']->set('http_logs.queue', 'default');

        // No test may run the real Composer or start a second artisan process.
        $app->instance(ComposerRequire::class, new FakeComposerRequire);
        $app->instance(SecondRun::class, new FakeSecondRun);
    }

    /**
     * Register an in-memory metrics store for the configured metrics driver.
     *
     * APM stays off without a store for the driver, so a test that expects capture needs one.
     * Call it from defineEnvironment() (pass the application) when the test relies on boot-time
     * registration, or from the test body (no argument) otherwise.
     */
    protected function useInMemoryMetricsStore(mixed $app = null): InMemoryMetricsStore
    {
        $app ??= $this->app;
        $store    = new InMemoryMetricsStore;
        $register = static function (AuditStores $stores) use ($store): void {
            $stores->extend(AuditStores::METRICS, $stores->driver(AuditStores::METRICS), static fn (): InMemoryMetricsStore => $store);
        };

        if ($app->resolved(AuditStores::class)) {
            $register($app->make(AuditStores::class));
        } else {
            $app->afterResolving(AuditStores::class, $register);
        }

        return $store;
    }
}
