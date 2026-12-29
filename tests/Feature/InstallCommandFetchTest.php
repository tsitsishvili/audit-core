<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Composer\InstalledVersions;
use ReflectionProperty;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Testing\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Feature\Concerns\InstallSandbox;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\StandInInstaller;

/** Fetching the packages the options name, and handing over to a second run. */
class InstallCommandFetchTest extends TestCase
{
    use InstallSandbox;

    private const UNTOUCHED = "APP_NAME=shop\n";

    public function test_a_named_storage_that_is_missing_is_fetched_and_a_second_run_finishes(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--no-interaction' => true])
            ->expectsOutputToContain('Installing: composer require tsitsishvili/audit-file')
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
        $this->assertSame([[['--http', '--http-driver=file', '--after-fetch=options'], false]], $this->secondRun()->runs);
        $this->assertSame(['.env'], array_values(array_diff(scandir($this->directory), ['.', '..'])));
        $this->assertSame(self::UNTOUCHED, file_get_contents($this->directory.'/.env'));
    }

    public function test_a_failed_composer_require_changes_nothing(): void
    {
        $this->useInstallers();
        $this->composer()->succeeds = false;

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--no-interaction' => true])
            ->expectsOutputToContain('composer require failed, so nothing was set up.')
            ->expectsOutputToContain('  composer require tsitsishvili/audit-file')
            ->expectsOutputToContain('  If composer is not on the PATH, pass --composer=/path/to/composer.phar.')
            ->assertExitCode(1);

        $this->assertSame([], $this->secondRun()->runs);
        $this->assertSame(self::UNTOUCHED, file_get_contents($this->directory.'/.env'));
    }

    public function test_the_second_runs_exit_code_is_the_first_runs(): void
    {
        $this->useInstallers();
        $this->secondRun()->exitCode = 1;

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--no-interaction' => true])
            ->expectsOutputToContain('The setup did not finish. Run php artisan elastic-audit:install again to complete it.')
            ->assertExitCode(1);
    }

    public function test_metrics_without_a_store_fetch_the_elasticsearch_driver(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/elastic-audit'], 'global']], $this->composer()->runs);
        $this->assertSame([[['--metrics', '--metrics-driver=elasticsearch', '--after-fetch=options'], false]], $this->secondRun()->runs);
    }

    public function test_another_metrics_driver_without_a_store_fails_as_before(): void
    {
        config(['elastic_audit_metrics.driver' => 'memory']);

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])
            ->expectsOutput('Performance and PHP profiles need a metrics store, and nothing provides one for the [memory] storage driver. Name a storage with --metrics-driver, or leave out --metrics and --profiles.')
            ->assertExitCode(1);

        $this->assertSame([], $this->composer()->runs);
    }

    public function test_the_metrics_driver_option_fetches_its_package(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--metrics-driver' => 'database', '--no-interaction' => true])
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-database'], 'global']], $this->composer()->runs);
        $this->assertSame([[['--metrics', '--metrics-driver=database', '--after-fetch=options'], false]], $this->secondRun()->runs);
    }

    public function test_without_a_storage_the_set_metrics_driver_is_fetched(): void
    {
        config(['elastic_audit_metrics.driver' => 'file']);
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
    }

    public function test_an_installed_storage_too_old_for_performance_is_required_again(): void
    {
        $this->useInstallers(new StandInInstaller('database', 'Database'));

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('tsitsishvili/elastic-audit')
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-database'], 'global']], $this->composer()->runs);
        $this->assertSame([[['--metrics', '--metrics-driver=database', '--after-fetch=options'], false]], $this->secondRun()->runs);
    }

    public function test_between_storages_too_old_for_performance_the_one_the_logs_use_is_required_again(): void
    {
        $this->useInstallers(new StandInInstaller('database', 'Database'), new StandInInstaller('file', 'Log files'));

        // An unexpected question fails the test.
        $this->artisan('elastic-audit:install', ['--activity' => true, '--activity-driver' => 'file', '--metrics' => true, '--no-interaction' => true])
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
    }

    public function test_a_second_run_fails_when_the_storage_still_cannot_hold_performance(): void
    {
        $this->useInstallers(new StandInInstaller('database', 'Database'));

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--metrics-driver' => 'database', '--after-fetch' => 'options', '--no-interaction' => true])
            ->expectsOutputToContain('tsitsishvili/audit-database is installed, but this version cannot store performance data.')
            ->doesntExpectOutputToContain('Installed but not loaded')
            ->assertExitCode(1);

        $this->assertSame([], $this->composer()->runs);
        $this->assertSame(self::UNTOUCHED, file_get_contents($this->directory.'/.env'));
    }

    public function test_an_unknown_metrics_driver_option_fails(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--metrics-driver' => 'nope', '--no-interaction' => true])
            ->expectsOutput('Unknown storage driver [nope] for Performance. Available: elasticsearch, database, file.')
            ->assertExitCode(1);

        $this->assertSame([], $this->composer()->runs);
    }

    public function test_all_fetches_nothing(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--all' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame([], $this->composer()->runs);
    }

    public function test_a_second_run_never_fetches(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--after-fetch' => 'options', '--no-interaction' => true])
            ->expectsOutputToContain(
                'Installed but not loaded: tsitsishvili/audit-file. Check that package discovery is on for them '
                .'(extra.laravel.dont-discover in composer.json) or run php artisan package:discover, '
                .'then run php artisan elastic-audit:install again.',
            )
            ->assertExitCode(1);

        $this->assertSame([], $this->composer()->runs);
        $this->assertSame(self::UNTOUCHED, file_get_contents($this->directory.'/.env'));
    }

    public function test_unknown_storage_fails_before_anything_changes(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--http' => true, '--storage' => ['redis'], '--no-interaction' => true])
            ->expectsOutput('Unknown storage [redis]. Available: elasticsearch, database, file.')
            ->assertExitCode(1);

        $this->assertSame([], $this->composer()->runs);
    }

    public function test_a_storage_named_twice_is_fetched_once(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--storage' => ['file', 'file'], '--no-interaction' => true])
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
        $this->assertSame([[['--http', '--http-driver=file', '--storage=file', '--after-fetch=options'], false]], $this->secondRun()->runs);
    }

    public function test_a_driver_option_for_a_feature_that_is_not_chosen_fetches_nothing(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--mcp' => true, '--http-driver' => 'file', '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame([], $this->composer()->runs);
    }

    public function test_an_extra_storage_and_the_composer_path_reach_the_processes(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', [
            '--activity'       => true, '--http' => true, '--activity-driver' => 'file', '--http-driver' => 'file',
            '--storage'        => ['elasticsearch'], '--composer' => '/opt/composer.phar', '--no-elasticsearch' => true,
            '--no-interaction' => true,
        ])->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/elastic-audit', 'tsitsishvili/audit-file'], '/opt/composer.phar']], $this->composer()->runs);
        $this->assertSame(
            [[['--activity', '--http', '--activity-driver=file', '--http-driver=file', '--storage=elasticsearch', '--no-elasticsearch', '--after-fetch=options'], false]],
            $this->secondRun()->runs,
        );
    }

    public function test_nothing_missing_runs_as_today(): void
    {
        [$file] = $this->useInstallers(new StandInInstaller('file', 'Log files'));

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--no-interaction' => true])
            ->expectsOutputToContain('Set up Log files: http')
            ->assertSuccessful();

        $this->assertSame([], $this->composer()->runs);
        $this->assertSame([], $this->secondRun()->runs);
        $this->assertSame([['http']], $file->setUps);
    }

    public function test_all_reaches_the_second_run_as_all(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--all' => true, '--http-driver' => 'file', '--no-interaction' => true])
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
        $this->assertSame([[['--all', '--http-driver=file', '--after-fetch=options'], false]], $this->secondRun()->runs);
    }

    public function test_a_second_run_fails_for_a_metrics_store_that_is_not_loaded(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--after-fetch' => 'options', '--no-interaction' => true])
            ->expectsOutputToContain('Installed but not loaded: tsitsishvili/elastic-audit.')
            ->assertExitCode(1);

        $this->assertSame([], $this->composer()->runs);
    }

    public function test_all_leaves_a_missing_laravel_mcp_to_the_developer_in_both_runs(): void
    {
        $this->withoutLaravelMcp(function (): void {
            $this->useInstallers();

            $this->artisan('elastic-audit:install', ['--all' => true, '--http-driver' => 'file', '--no-interaction' => true])
                ->assertExitCode(0);

            $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
            $this->assertSame(
                [[['--all', '--http-driver=file', '--after-fetch=options'], false]],
                $this->secondRun()->runs,
            );

            $this->useInstallers(new StandInInstaller('file', 'Log files'));

            $this->artisan('elastic-audit:install', ['--all' => true, '--http-driver' => 'file', '--after-fetch' => 'options', '--no-interaction' => true])
                ->expectsOutputToContain('MCP server: run composer require laravel/mcp:^1.3.')
                ->assertSuccessful();
        });
    }

    public function test_the_mcp_option_fetches_a_missing_laravel_mcp(): void
    {
        $this->withoutLaravelMcp(function (): void {
            $this->useInstallers();

            $this->artisan('elastic-audit:install', ['--mcp' => true, '--no-interaction' => true])->assertExitCode(0);

            $this->assertSame([[['laravel/mcp:^1.3'], 'global']], $this->composer()->runs);
            $this->assertSame([[['--mcp', '--after-fetch=options'], false]], $this->secondRun()->runs);

            // Still missing in the second run: listed as left, never fetched again.
            $this->artisan('elastic-audit:install', ['--mcp' => true, '--after-fetch' => 'options', '--no-interaction' => true])
                ->expectsOutputToContain('MCP server: run composer require laravel/mcp:^1.3.')
                ->assertSuccessful();

            $this->assertCount(1, $this->composer()->runs);
        });
    }

    public function test_ticking_the_mcp_server_fetches_a_missing_laravel_mcp(): void
    {
        $this->withoutLaravelMcp(function (): void {
            $this->useInstallers();

            $this->artisan('elastic-audit:install')
                ->expectsQuestion('Which features do you want to set up?', ['mcp'])
                ->assertExitCode(0);

            $this->assertSame([[['laravel/mcp:^1.3'], 'global']], $this->composer()->runs);
            $this->assertSame([[['--mcp', '--after-fetch=checklist'], true]], $this->secondRun()->runs);
        });
    }

    public function test_a_storage_named_only_by_storage_is_not_used_for_the_logs(): void
    {
        $this->skipWithoutEnvWriter();
        [$database] = $this->useInstallers(new StandInInstaller('database', 'Database'));

        $this->artisan('elastic-audit:install', ['--http' => true, '--storage' => ['database'], '--no-interaction' => true])
            ->expectsOutputToContain('Database is installed but not used in this environment')
            ->expectsOutputToContain('HTTP logs are on but nothing stores them: the [elasticsearch] storage driver is not installed.')
            ->assertSuccessful();

        $this->assertSame([], $database->setUps);
        $this->assertArrayNotHasKey('HTTP_LOGS_DRIVER', $this->env('.env'));
    }

    public function test_the_default_driver_skips_a_storage_named_by_storage(): void
    {
        $this->skipWithoutEnvWriter();
        [$database, $file] = $this->useInstallers(
            new StandInInstaller('database', 'Database'),
            new StandInInstaller('file', 'Log files'),
        );

        $this->artisan('elastic-audit:install', ['--http' => true, '--storage' => ['database'], '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame([['http']], $file->setUps);
        $this->assertSame([], $database->setUps);
        $this->assertSame('file', $this->env('.env')['HTTP_LOGS_DRIVER']);
    }

    public function test_the_configured_driver_wins_even_when_storage_names_it(): void
    {
        config(['http_logs.driver' => 'database']);
        [$database] = $this->useInstallers(new StandInInstaller('database', 'Database'));

        $this->artisan('elastic-audit:install', ['--http' => true, '--storage' => ['database'], '--no-interaction' => true])
            ->doesntExpectOutputToContain('is installed but not used')
            ->assertSuccessful();

        $this->assertSame([['http']], $database->setUps);
    }

    public function test_core_alone_fetches_a_storage_named_only_by_storage(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--http' => true, '--storage' => ['database'], '--no-interaction' => true])
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-database'], 'global']], $this->composer()->runs);
        $this->assertSame([[['--http', '--storage=database', '--after-fetch=options'], false]], $this->secondRun()->runs);
    }

    public function test_ticking_a_storage_that_storage_names_still_selects_it(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--http' => true, '--storage' => ['database']])
            ->expectsQuestion('Which storage do you want to install?', ['database'])
            ->assertExitCode(0);

        $this->assertSame([[['--http', '--http-driver=database', '--storage=database', '--after-fetch=options'], true]], $this->secondRun()->runs);
    }

    public function test_all_leaves_performance_off_when_storage_names_its_storage(): void
    {
        $this->skipWithoutEnvWriter();
        [, $elasticsearch] = $this->useInstallers(
            new StandInInstaller('file', 'Log files'),
            new StandInInstaller('elasticsearch', 'Elasticsearch'),
        );
        $this->useInMemoryMetricsStore();

        $this->artisan('elastic-audit:install', [
            '--all'            => true, '--http-driver' => 'file', '--activity-driver' => 'file',
            '--storage'        => ['elasticsearch'],
            '--no-interaction' => true,
        ])
            ->expectsOutputToContain('Elasticsearch is installed but not used in this environment')
            ->assertSuccessful();

        $this->assertSame([], $elasticsearch->setUps);
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_METRICS_ENABLED', $this->env('.env'));
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_PROFILES_ENABLED', $this->env('.env'));
    }

    public function test_the_metrics_option_still_uses_a_storage_that_storage_names(): void
    {
        $this->skipWithoutEnvWriter();
        [, $elasticsearch] = $this->useInstallers(
            new StandInInstaller('file', 'Log files'),
            new StandInInstaller('elasticsearch', 'Elasticsearch'),
        );
        $this->useInMemoryMetricsStore();

        $this->artisan('elastic-audit:install', [
            '--all'            => true, '--http-driver' => 'file', '--activity-driver' => 'file',
            '--storage'        => ['elasticsearch'], '--metrics' => true,
            '--no-interaction' => true,
        ])
            ->doesntExpectOutputToContain('Elasticsearch is installed but not used')
            ->assertSuccessful();

        $this->assertSame([['metrics']], $elasticsearch->setUps);
        $this->assertSame('true', $this->env('.env')['ELASTIC_AUDIT_METRICS_ENABLED']);
    }

    public function test_an_interactive_run_says_when_no_terminal_can_be_handed_on(): void
    {
        $this->useInstallers();
        $this->secondRun()->terminal = false;

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file'])
            ->expectsOutputToContain('The rest of the setup runs unattended')
            ->assertExitCode(0);
    }

    public function test_an_interactive_run_with_a_terminal_says_nothing_about_it(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file'])
            ->doesntExpectOutputToContain('The rest of the setup runs unattended')
            ->assertExitCode(0);
    }

    public function test_the_environment_option_reaches_the_second_run(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', [
            '--http' => true, '--http-driver' => 'file', '--env' => 'staging', '--no-interaction' => true,
        ])->assertExitCode(0);

        $this->assertSame(
            [[['--http', '--http-driver=file', '--env=staging', '--after-fetch=options'], false]],
            $this->secondRun()->runs,
        );
    }

    public function test_an_environment_that_is_not_a_plain_name_is_not_handed_on(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', [
            '--http' => true, '--http-driver' => 'file', '--env' => 'a b;c', '--no-interaction' => true,
        ])->assertExitCode(0);

        $this->assertSame([[['--http', '--http-driver=file', '--after-fetch=options'], false]], $this->secondRun()->runs);
    }

    /** Run the callback while Composer's list of installed packages lacks laravel/mcp, a dev dependency here. */
    private function withoutLaravelMcp(callable $callback): void
    {
        InstalledVersions::getAllRawData(); // Fills the per-vendor list.

        $property  = new ReflectionProperty(InstalledVersions::class, 'installedByVendor');
        $installed = $property->getValue();

        $property->setValue(null, array_map(static function (array $data): array {
            unset($data['versions']['laravel/mcp']);

            return $data;
        }, $installed));

        try {
            $this->assertFalse(ElasticAuditMcp::laravelMcpSupported());

            $callback();
        } finally {
            $property->setValue(null, $installed);
        }
    }
}
