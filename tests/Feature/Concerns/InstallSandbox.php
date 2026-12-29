<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Concerns;

use Dotenv\Dotenv;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use ReflectionProperty;
use Tsitsishvili\ElasticAudit\Console\Install\ComposerRequire;
use Tsitsishvili\ElasticAudit\Console\Install\SecondRun;
use Tsitsishvili\ElasticAudit\Contracts\Storage\StorageInstaller;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\FakeComposerRequire;
use Tsitsishvili\ElasticAudit\Testing\FakeSecondRun;
use Tsitsishvili\ElasticAudit\Testing\InMemoryMetricsStore;

/**
 * Runs the install command against an application in a temporary directory, with the storage installers a test names.
 */
trait InstallSandbox
{
    protected string $directory;

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        $this->directory = sys_get_temp_dir().'/elastic-audit-install-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory.'/.env', "APP_NAME=shop\n");

        $app->useConfigPath($this->directory.'/config');
        $app->useAppPath($this->directory.'/app');
        $app->usePublicPath($this->directory.'/public');
        $app->useDatabasePath($this->directory.'/database');
        $app->useEnvironmentPath($this->directory);
        $app['config']->set('app.name', 'shop');
    }

    /**
     * Replace the tagged storage installers with the given ones, in that order; none means no storage is installed.
     *
     * @template TInstaller of StorageInstaller
     *
     * @param  TInstaller  ...$installers
     * @return array<int, TInstaller>
     */
    protected function useInstallers(StorageInstaller ...$installers): array
    {
        $abstracts = [];

        foreach ($installers as $installer) {
            $this->app->instance($abstracts[] = 'test.installer.'.$installer->driver(), $installer);
        }

        $tags = new ReflectionProperty(Container::class, 'tags');
        $all  = $tags->getValue($this->app);

        $all['elastic-audit.installers'] = $abstracts;

        $tags->setValue($this->app, $all);

        return $installers;
    }

    /** Register a metrics store for each driver, as a driver package that can hold performance data does. */
    protected function holdPerformance(string ...$drivers): void
    {
        foreach ($drivers as $driver) {
            $this->app->make(AuditStores::class)->extend(AuditStores::METRICS, $driver, static fn (): InMemoryMetricsStore => new InMemoryMetricsStore);
        }
    }

    /** @return array<string, string|null> */
    protected function env(string $file): array
    {
        return Dotenv::parse((string) file_get_contents($this->directory.'/'.$file));
    }

    protected function skipWithoutEnvWriter(): void
    {
        if (! method_exists(Env::class, 'writeVariables')) {
            $this->markTestSkipped('Env::writeVariables needs Laravel 12.15+');
        }
    }

    protected function composer(): FakeComposerRequire
    {
        /** @var FakeComposerRequire */
        return $this->app->make(ComposerRequire::class);
    }

    protected function secondRun(): FakeSecondRun
    {
        /** @var FakeSecondRun */
        return $this->app->make(SecondRun::class);
    }
}
