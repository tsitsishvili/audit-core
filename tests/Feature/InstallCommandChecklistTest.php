<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryHttpLogStore;
use Tsitsishvili\ElasticAudit\Testing\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Feature\Concerns\InstallSandbox;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\StandInInstaller;

/** The questions that pick features and storage, and what their answers fetch. */
class InstallCommandChecklistTest extends TestCase
{
    use InstallSandbox;

    private const CHECKLIST = 'Which features do you want to set up?';

    private const FEATURES = [
        'activity' => 'Activity logs   model changes and who made them',
        'http'     => 'HTTP logs       outgoing calls and incoming callbacks',
        'metrics'  => 'Performance     requests, queries, jobs (APM)',
        'profiles' => 'PHP profiles    part of Performance; needs Excimer or XHProf',
        'mcp'      => 'MCP server      ask Claude/ChatGPT; needs laravel/mcp',
    ];

    private const STORAGE = 'Which storage do you want to install?';

    private const HTTP_STORAGE = 'Where should HTTP logs be stored?';

    private const ACTIVITY_STORAGE = 'Where should activity logs be stored?';

    private const TABLE = ['elasticsearch' => 'Elasticsearch', 'database' => 'Database', 'file' => 'Log files'];

    public function test_core_alone_asks_what_to_install_and_fetches_the_ticked_storage(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install')
            ->expectsChoice(self::CHECKLIST, ['http'], self::FEATURES)
            ->expectsChoice(self::STORAGE, ['file', 'elasticsearch'], self::TABLE)
            ->expectsChoice(self::HTTP_STORAGE, 'file', ['elasticsearch' => 'Elasticsearch', 'file' => 'Log files'])
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/elastic-audit', 'tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
        $this->assertSame(
            [[['--http', '--http-driver=file', '--storage=elasticsearch', '--after-fetch=checklist'], true]],
            $this->secondRun()->runs,
        );
    }

    public function test_ticking_performance_with_no_storage_asks_which_to_install(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install')
            ->expectsChoice(self::CHECKLIST, ['metrics'], self::FEATURES)
            ->expectsChoice(self::STORAGE, ['database'], self::TABLE)
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-database'], 'global']], $this->composer()->runs);
        $this->assertSame([[['--metrics', '--metrics-driver=database', '--after-fetch=checklist'], true]], $this->secondRun()->runs);
    }

    public function test_performance_with_no_storage_needs_one_picked(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--metrics' => true])
            ->expectsChoice(self::STORAGE, [], self::TABLE)
            ->expectsOutputToContain('Pick at least one storage.')
            ->assertExitCode(1);

        $this->assertSame([], $this->composer()->runs);
    }

    public function test_ticking_performance_asks_no_storage_question_when_an_installed_storage_holds_it(): void
    {
        [$elasticsearch] = $this->useInstallers(new StandInInstaller('elasticsearch', 'Elasticsearch'));
        $this->holdPerformance('elasticsearch');

        // An unexpected question fails the test.
        $this->artisan('elastic-audit:install')
            ->expectsChoice(self::CHECKLIST, ['metrics'], self::FEATURES)
            ->assertSuccessful();

        $this->assertSame([['metrics']], $elasticsearch->setUps);
    }

    public function test_performance_can_go_to_a_ticked_storage_beside_an_installed_one(): void
    {
        $this->useInstallers(new StandInInstaller('elasticsearch', 'Elasticsearch'));
        $this->holdPerformance('elasticsearch');

        $this->artisan('elastic-audit:install', ['--http' => true, '--metrics' => true])
            ->expectsChoice(self::STORAGE, ['elasticsearch', 'file'], ['elasticsearch' => 'Elasticsearch (installed)'] + self::TABLE)
            ->expectsChoice(self::HTTP_STORAGE, 'elasticsearch', ['elasticsearch' => 'Elasticsearch', 'file' => 'Log files'])
            ->expectsChoice('Where should performance data be stored?', 'file', ['elasticsearch' => 'Elasticsearch', 'file' => 'Log files'])
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
        $this->assertSame(
            [[['--http', '--metrics', '--http-driver=elasticsearch', '--metrics-driver=file', '--after-fetch=options'], true]],
            $this->secondRun()->runs,
        );
    }

    public function test_installed_storage_is_shown_installed_and_stays_whatever_is_unticked(): void
    {
        [$database] = $this->useInstallers(new StandInInstaller('database', 'Database'));

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::STORAGE, [], ['elasticsearch' => 'Elasticsearch', 'database' => 'Database (installed)', 'file' => 'Log files'])
            ->assertSuccessful();

        $this->assertSame([], $this->composer()->runs);
        $this->assertSame([['activity']], $database->setUps);
    }

    public function test_an_installed_storage_outside_the_table_is_listed_last_and_never_fetched(): void
    {
        [$redis] = $this->useInstallers(new StandInInstaller('redis', 'Redis'));

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::STORAGE, [], self::TABLE + ['redis' => 'Redis (installed)'])
            ->assertSuccessful();

        $this->assertSame([], $this->composer()->runs);
        $this->assertSame([['activity']], $redis->setUps);
    }

    public function test_no_storage_question_when_every_table_storage_is_installed(): void
    {
        $this->useInstallers(
            new StandInInstaller('elasticsearch', 'Elasticsearch'),
            new StandInInstaller('database', 'Database'),
            new StandInInstaller('file', 'Log files'),
        );

        // An unexpected question fails the test.
        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'file', self::TABLE)
            ->assertSuccessful();
    }

    public function test_with_nothing_installed_one_storage_has_to_be_picked(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::STORAGE, [], self::TABLE)
            ->expectsOutputToContain('Pick at least one storage.')
            ->assertExitCode(1);

        $this->assertSame([], $this->composer()->runs);

        // In a terminal the question is asked again; in tests Laravel ends the run at the first invalid answer.
        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::STORAGE, ['file'], self::TABLE)
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
    }

    public function test_a_store_registered_without_an_installer_lets_the_checklist_stay_empty(): void
    {
        $this->useInstallers();
        $this->app->make(AuditStores::class)->extend(AuditStores::ACTIVITY, 'elasticsearch', static fn (): InMemoryActivityLogStore => new InMemoryActivityLogStore);

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::STORAGE, [], self::TABLE)
            ->assertSuccessful();

        $this->assertSame([], $this->composer()->runs);
    }

    public function test_a_second_run_after_the_checklist_switches_unticked_features_off(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useInstallers(new StandInInstaller('file', 'Log files'));

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--after-fetch' => 'checklist', '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame('true', $this->env('.env')['HTTP_LOGS_ENABLED']);
        $this->assertSame('false', $this->env('.env')['ACTIVITY_LOGS_ENABLED']);
    }

    public function test_a_second_run_after_options_leaves_other_features_alone(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useInstallers(new StandInInstaller('file', 'Log files'));

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--after-fetch' => 'options', '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertArrayNotHasKey('ACTIVITY_LOGS_ENABLED', $this->env('.env'));
    }

    public function test_ticking_performance_and_a_missing_storage_fetches_that_storage_only(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install')
            ->expectsChoice(self::CHECKLIST, ['http', 'metrics'], self::FEATURES)
            ->expectsChoice(self::STORAGE, ['file'], self::TABLE)
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
        $this->assertSame(
            [[['--http', '--metrics', '--http-driver=file', '--metrics-driver=file', '--after-fetch=checklist'], true]],
            $this->secondRun()->runs,
        );
    }

    public function test_the_performance_hint_is_the_same_with_and_without_a_metrics_store(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install')
            ->expectsChoice(self::CHECKLIST, ['mcp'], self::FEATURES)
            ->assertSuccessful();

        $this->useInMemoryMetricsStore();

        $this->artisan('elastic-audit:install')
            ->expectsChoice(self::CHECKLIST, ['metrics'], self::FEATURES)
            ->assertSuccessful();

        $this->assertSame([], $this->composer()->runs);
    }

    public function test_a_second_run_does_not_ask_what_to_install(): void
    {
        [$database] = $this->useInstallers(new StandInInstaller('database', 'Database'));

        // An unexpected question fails the test.
        $this->artisan('elastic-audit:install', ['--activity' => true, '--after-fetch' => 'checklist'])
            ->assertSuccessful();

        $this->assertSame([['activity']], $database->setUps);
    }

    public function test_without_a_terminal_the_first_registered_storage_stays_the_default(): void
    {
        [$file, $database] = $this->useInstallers(
            new StandInInstaller('file', 'Log files'),
            new StandInInstaller('database', 'Database'),
        );

        $this->artisan('elastic-audit:install', ['--activity' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame([['activity']], $file->setUps);
        $this->assertSame([], $database->setUps);
    }

    public function test_an_applications_own_store_is_left_alone(): void
    {
        $this->skipWithoutEnvWriter();
        [$elasticsearch] = $this->useInstallers(new StandInInstaller('elasticsearch', 'Elasticsearch'));
        $this->useOwnHttpStore();

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame([], $elasticsearch->setUps);
        $this->assertArrayNotHasKey('HTTP_LOGS_DRIVER', $this->env('.env'));
        $this->assertSame('true', $this->env('.env')['HTTP_LOGS_ENABLED']);
    }

    public function test_a_driver_option_moves_an_applications_own_store(): void
    {
        $this->skipWithoutEnvWriter();
        [$elasticsearch] = $this->useInstallers(new StandInInstaller('elasticsearch', 'Elasticsearch'));
        $this->useOwnHttpStore();

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'elasticsearch', '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame([['http']], $elasticsearch->setUps);
        $this->assertSame('elasticsearch', $this->env('.env')['HTTP_LOGS_DRIVER']);
    }

    public function test_an_empty_storage_answer_is_fine_when_only_a_decided_feature_lacks_a_store(): void
    {
        $this->useInstallers();
        $this->app->make(AuditStores::class)->extend(AuditStores::ACTIVITY, 'elasticsearch', static fn (): InMemoryActivityLogStore => new InMemoryActivityLogStore);

        $this->artisan('elastic-audit:install', ['--activity' => true, '--http' => true, '--http-driver' => 'file'])
            ->expectsChoice(self::STORAGE, [], self::TABLE)
            ->assertExitCode(0);

        $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
    }

    public function test_a_second_run_leaves_an_applications_own_store_alone(): void
    {
        $this->skipWithoutEnvWriter();
        [$elasticsearch] = $this->useInstallers(new StandInInstaller('elasticsearch', 'Elasticsearch'));
        $this->useInMemoryMetricsStore();
        $this->useOwnHttpStore();

        $this->artisan('elastic-audit:install', ['--http' => true, '--metrics' => true, '--after-fetch' => 'checklist', '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame([['metrics']], $elasticsearch->setUps);
        $this->assertArrayNotHasKey('HTTP_LOGS_DRIVER', $this->env('.env'));
        $this->assertSame('true', $this->env('.env')['HTTP_LOGS_ENABLED']);
    }

    public function test_an_interactive_run_asks_nothing_about_an_applications_own_store(): void
    {
        $installers = $this->useInstallers(
            new StandInInstaller('elasticsearch', 'Elasticsearch'),
            new StandInInstaller('database', 'Database'),
            new StandInInstaller('file', 'Log files'),
        );
        $this->useOwnHttpStore();

        // An unexpected question fails the test.
        $this->artisan('elastic-audit:install', ['--http' => true])->assertSuccessful();

        foreach ($installers as $installer) {
            $this->assertSame([], $installer->setUps);
        }
    }

    /** Store HTTP logs in a store of the application's own: registered, with no storage installer. */
    private function useOwnHttpStore(): void
    {
        config(['http_logs.driver' => 'custom']);
        $this->app->make(AuditStores::class)->extend(AuditStores::HTTP, 'custom', static fn (): InMemoryHttpLogStore => new InMemoryHttpLogStore);
    }
}
