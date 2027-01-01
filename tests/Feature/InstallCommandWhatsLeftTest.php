<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Feature\Concerns\InstallSandbox;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\StandInInstaller;

/** The "What's left" lines for unused storage and for subsystems nothing stores. */
class InstallCommandWhatsLeftTest extends TestCase
{
    use InstallSandbox;

    private const UNUSED = 'Database is installed but not used in this environment: where it is wanted, set HTTP_LOGS_DRIVER, ACTIVITY_LOGS_DRIVER or ELASTIC_AUDIT_METRICS_DRIVER to database and run php artisan elastic-audit:install.';

    public function test_an_extra_storage_is_listed_and_not_set_up(): void
    {
        [$file, $database] = $this->useInstallers(new StandInInstaller('file', 'Log files'), new StandInInstaller('database', 'Database'));

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--storage' => ['database', 'database', 'file'], '--no-interaction' => true])
            ->expectsOutputToContain(self::UNUSED)
            ->doesntExpectOutputToContain('Log files is installed but not used')
            ->assertSuccessful();

        $this->assertSame([['http']], $file->setUps);
        $this->assertSame([], $database->setUps);
        $this->assertSame(0, $database->environments);
    }

    public function test_an_extra_storages_files_are_published(): void
    {
        $this->useInstallers(new StandInInstaller('file', 'Log files'), new StandInInstaller('database', 'Database'));

        $source = $this->directory.'/audit_database.stub';
        file_put_contents($source, "<?php\n");

        $provider = new class($this->app) extends ServiceProvider
        {
            public function offer(string $from, string $to): void
            {
                $this->publishes([$from => $to], 'elastic-audit-database');
            }
        };
        $provider->offer($source, config_path('audit_database.php'));

        try {
            $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--storage' => ['database'], '--no-interaction' => true])
                ->assertSuccessful();

            $this->assertFileExists(config_path('audit_database.php'));
        } finally {
            // Publishable paths are static, so they would outlive this test.
            unset(ServiceProvider::$publishes[$provider::class], ServiceProvider::$publishGroups['elastic-audit-database'][$source]);
        }
    }

    public function test_core_alone_succeeds_as_before_and_says_nothing_stores_the_logs(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-interaction' => true])
            ->expectsOutputToContain('HTTP logs are on but nothing stores them: the [elasticsearch] storage driver is not installed. Run php artisan elastic-audit:install --http --http-driver=<driver> (elasticsearch, database or file), or set HTTP_LOGS_ENABLED=false.')
            ->expectsOutputToContain('Activity logs are on but nothing stores them: the [elasticsearch] storage driver is not installed. Run php artisan elastic-audit:install --activity --activity-driver=<driver> (elasticsearch, database or file), or set ACTIVITY_LOGS_ENABLED=false.')
            ->assertSuccessful();
    }

    public function test_a_subsystem_with_a_registered_store_or_switched_off_gets_no_line(): void
    {
        $this->useInstallers();
        config(['activity_logs.enabled' => false]);
        $this->app->make(AuditStores::class)->extend(AuditStores::HTTP, 'elasticsearch', static fn (): InMemoryHttpLogStore => new InMemoryHttpLogStore);

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('nothing stores them')
            ->assertSuccessful();
    }

    public function test_a_problem_the_health_report_listed_is_not_listed_again(): void
    {
        $this->useInstallers(new StandInInstaller('database', 'Database', wantsHealth: true));

        // Artisan::call, because artisan() mocks the output the installer reads the health report from.
        $exitCode = Artisan::call('elastic-audit:install', ['--http' => true, '--no-interaction' => true]);
        $output   = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Health: HTTP logs use the [database] storage driver, which no installed package provides.', $output);
        $this->assertStringNotContainsString('nothing stores them', $output);
    }

    public function test_a_chosen_driver_with_a_store_gets_no_line_when_env_cannot_be_written(): void
    {
        unlink($this->directory.'/.env');
        $this->useInstallers(new StandInInstaller('file', 'Log files'));
        config(['activity_logs.enabled' => false]);
        $this->app->make(AuditStores::class)->extend(AuditStores::HTTP, 'file', static fn (): InMemoryHttpLogStore => new InMemoryHttpLogStore);

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--no-interaction' => true])
            ->doesntExpectOutputToContain('nothing stores them')
            ->assertSuccessful();
    }

    public function test_the_line_names_the_chosen_driver_when_env_cannot_be_written(): void
    {
        unlink($this->directory.'/.env');
        $this->useInstallers(new StandInInstaller('file', 'Log files'));
        config(['activity_logs.enabled' => false]);
        config(['http_logs.enabled' => false]);

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--no-interaction' => true])
            ->expectsOutputToContain('HTTP logs are on but nothing stores them: the [file] storage driver is not installed.')
            ->assertSuccessful();
    }
}
