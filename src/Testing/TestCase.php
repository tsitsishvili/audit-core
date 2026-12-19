<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing;

use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEntityType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestEventType;
use Tsitsishvili\ElasticAudit\Testing\Fixtures\TestProvider;

abstract class TestCase extends OrchestraTestCase
{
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
    }
}
