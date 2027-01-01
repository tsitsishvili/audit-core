<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Tsitsishvili\ElasticAudit\Console\InstallCommand;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\InMemoryMetricsStore;
use Tsitsishvili\ElasticAudit\Testing\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Feature\Concerns\InstallSandbox;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\StandInInstaller;

class InstallCommandTest extends TestCase
{
    use InstallSandbox;

    private const ACTIVITY_STORAGE = 'Where should activity logs be stored?';

    private const PERFORMANCE_STORAGE = 'Where should performance data be stored?';

    private const STORAGE_CHOICES = ['elasticsearch' => 'Elasticsearch', 'database' => 'Database'];

    public function test_enabled_features_reflect_current_switches(): void
    {
        config([
            'activity_logs.enabled'                  => true,
            'http_logs.enabled'                      => true,
            'elastic_audit_metrics.enabled'          => false,
            'elastic_audit_metrics.profiles.enabled' => true,
            'elastic_audit_mcp.enabled'              => false,
        ]);
        $command = $this->app->make(InstallCommand::class);

        $this->assertSame(['activity', 'http'], $command->enabledFeatures());

        config(['elastic_audit_metrics.enabled' => true]);

        $this->assertSame(['activity', 'http', 'metrics', 'profiles'], $command->enabledFeatures());
    }

    public function test_missing_env_prints_the_lines(): void
    {
        unlink($this->directory.'/.env');

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true, '--no-interaction' => true])
            ->expectsOutputToContain('HTTP_LOGS_ENABLED=true')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->directory.'/.env');
    }

    public function test_default_app_name_warns(): void
    {
        config(['app.name' => 'Laravel']);

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true, '--no-interaction' => true])
            ->expectsOutputToContain('grouped by app name')
            ->assertExitCode(0);
    }

    public function test_next_steps_name_the_mcp_auth_guard(): void
    {
        config(['auth.guards.sanctum' => ['driver' => 'session', 'provider' => 'users']]);

        $this->artisan('elastic-audit:install', ['--mcp' => true, '--no-elasticsearch' => true])
            ->expectsOutputToContain('MCP server: people log in through the sanctum auth guard. Claude and ChatGPT log in over OAuth, which needs Passport. See MCP.md#login-oauth-for-claude-and-chatgpt')
            ->doesntExpectOutputToContain('ELASTIC_AUDIT_MCP_GUARD')
            ->assertExitCode(0);
    }

    public function test_next_steps_say_when_no_mcp_auth_guard_can_be_chosen(): void
    {
        $this->artisan('elastic-audit:install', ['--mcp' => true, '--no-elasticsearch' => true])
            ->expectsOutputToContain('MCP server: no auth guard for the route: config/auth.php defines neither an api nor a sanctum guard. Set ELASTIC_AUDIT_MCP_GUARD to one of its guards. See MCP.md#login-oauth-for-claude-and-chatgpt')
            ->doesntExpectOutputToContain('people log in through')
            ->assertExitCode(0);
    }

    public function test_unknown_driver_option_fails(): void
    {
        $this->useStandIns();

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'redis', '--no-interaction' => true])
            ->expectsOutput('Unknown storage driver [redis] for HTTP logs. Available: elasticsearch, database, file.')
            ->assertExitCode(1);

        $this->assertSame(['.env'], array_values(array_diff(scandir($this->directory), ['.', '..'])));
        $this->assertSame("APP_NAME=shop\n", file_get_contents($this->directory.'/.env'));
    }

    public function test_metrics_are_offered_when_any_metrics_store_is_registered(): void
    {
        config(['elastic_audit_metrics.driver' => 'memory']);
        $this->app->make(AuditStores::class)->extend(AuditStores::METRICS, 'memory', static fn (): InMemoryMetricsStore => new InMemoryMetricsStore);

        // No Elasticsearch installer is registered, yet metrics and profiles are offered.
        $this->artisan('elastic-audit:install', ['--no-interaction' => true])
            ->expectsOutput('Pick features with --all or --activity/--http/--metrics/--profiles/--mcp.')
            ->assertExitCode(1);

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('need a metrics store')
            ->assertSuccessful();
    }

    public function test_an_empty_metrics_driver_falls_back_to_elasticsearch_like_runtime(): void
    {
        config(['elastic_audit_metrics.driver' => '']);
        $this->app->make(AuditStores::class)->extend(AuditStores::METRICS, 'elasticsearch', static fn (): InMemoryMetricsStore => new InMemoryMetricsStore);

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('need a metrics store')
            ->assertSuccessful();
    }

    public function test_elasticsearch_sets_up_only_its_features(): void
    {
        $this->skipWithoutEnvWriter();
        [$elasticsearch, $database] = $this->useStandIns();
        $this->useInMemoryMetricsStore();

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'database', '--metrics' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Set up Database: http')
            ->expectsOutputToContain('Set up Elasticsearch: metrics')
            ->doesntExpectOutputToContain('Set up Elasticsearch: http')
            ->assertSuccessful();

        $this->assertSame('database', $this->env('.env')['HTTP_LOGS_DRIVER']);
        $this->assertSame([['metrics']], $elasticsearch->setUps);
        $this->assertSame([['http']], $database->setUps);
    }

    public function test_health_runs_once_after_every_storage_is_set_up(): void
    {
        $this->skipWithoutEnvWriter();
        [$elasticsearch, $database] = $this->useStandIns(wantsHealth: true);
        $this->useInMemoryMetricsStore();

        $runs = 0;
        Artisan::registerCommand(new class($runs) extends Command
        {
            protected $signature = 'elastic-audit:health {--all} {--json}';

            public function __construct(private int &$runs)
            {
                parent::__construct();
            }

            public function handle(): int
            {
                $this->runs++;
                $this->line((string) json_encode(['checks' => [['status' => 'ok', 'message' => 'Health ran.']]]));

                return self::SUCCESS;
            }
        });

        $this->artisan('elastic-audit:install', ['--activity' => true, '--metrics' => true])
            ->expectsChoice('Which storage do you want to install?', [], ['elasticsearch' => 'Elasticsearch (installed)', 'database' => 'Database (installed)', 'file' => 'Log files'])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'database', self::STORAGE_CHOICES)
            ->expectsOutputToContain('Health ran.')
            ->assertSuccessful();

        $this->assertSame([['metrics']], $elasticsearch->setUps);
        $this->assertSame([['activity']], $database->setUps);
        $this->assertSame(1, $runs, 'one health report after both storages, not one per storage');
    }

    public function test_performance_goes_to_the_one_installed_storage_without_a_question(): void
    {
        $this->skipWithoutEnvWriter();
        [$database] = $this->useInstallers(new StandInInstaller('database', 'Database'));
        $this->holdPerformance('database');

        // An unexpected question fails the test.
        $this->artisan('elastic-audit:install', ['--metrics' => true])->assertSuccessful();

        $this->assertSame('true', $this->env('.env')['ELASTIC_AUDIT_METRICS_ENABLED']);
        $this->assertSame('database', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
        $this->assertSame([['metrics']], $database->setUps);
        $this->assertSame([], $this->composer()->runs);
    }

    public function test_performance_asks_where_when_two_storages_can_hold_it(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useStandIns();
        $this->holdPerformance('elasticsearch', 'database');

        $this->artisan('elastic-audit:install', ['--metrics' => true])
            ->expectsChoice(self::PERFORMANCE_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->assertSuccessful();

        $this->assertSame('elasticsearch', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
    }

    public function test_performance_defaults_to_where_the_logs_go(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useStandIns();
        $this->holdPerformance('elasticsearch', 'database');
        $this->storeActivityInDatabase();

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame('database', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
    }

    public function test_performance_follows_the_storage_chosen_for_the_logs_in_the_same_run(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useInstallers(new StandInInstaller('elasticsearch', 'Elasticsearch'), new StandInInstaller('file', 'Log files'));
        $this->holdPerformance('elasticsearch', 'file');

        $this->artisan('elastic-audit:install', ['--activity' => true, '--metrics' => true, '--activity-driver' => 'file', '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame('file', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
    }

    public function test_performance_stays_with_the_activity_logs_when_only_the_http_logs_move(): void
    {
        $this->skipWithoutEnvWriter();
        config(['elastic_audit_metrics.enabled' => true]);
        $this->useInstallers(new StandInInstaller('elasticsearch', 'Elasticsearch'), new StandInInstaller('file', 'Log files'));
        $this->holdPerformance('elasticsearch', 'file');
        $this->app->make(AuditStores::class)->extend(AuditStores::ACTIVITY, 'elasticsearch', static fn (): InMemoryActivityLogStore => new InMemoryActivityLogStore);

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--metrics' => true, '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame('file', $this->env('.env')['HTTP_LOGS_DRIVER']);
        $this->assertSame('elasticsearch', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
    }

    public function test_performance_follows_the_http_logs_when_no_store_holds_the_activity_logs(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useInstallers(new StandInInstaller('elasticsearch', 'Elasticsearch'), new StandInInstaller('file', 'Log files'));
        $this->holdPerformance('elasticsearch', 'file');

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'file', '--metrics' => true, '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame('file', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
    }

    public function test_a_set_driver_that_is_not_installed_gives_way_to_the_one_storage_that_is(): void
    {
        $this->skipWithoutEnvWriter();
        // As a config published by core 1.1 to 1.4 leaves it.
        config(['elastic_audit_metrics.driver' => 'elasticsearch']);
        [$database] = $this->useInstallers(new StandInInstaller('database', 'Database'));
        $this->holdPerformance('database');

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame('database', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
        $this->assertSame([['metrics']], $database->setUps);
        $this->assertSame([], $this->composer()->runs);
    }

    public function test_a_set_metrics_driver_is_the_default(): void
    {
        $this->skipWithoutEnvWriter();
        config(['elastic_audit_metrics.driver' => 'elasticsearch']);
        $this->useStandIns();
        $this->holdPerformance('elasticsearch', 'database');
        $this->storeActivityInDatabase();

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame('elasticsearch', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
    }

    public function test_the_default_for_performance_skips_a_storage_named_by_storage(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useInstallers(new StandInInstaller('database', 'Database'), new StandInInstaller('file', 'Log files'));
        $this->holdPerformance('database', 'file');

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--storage' => ['database'], '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame('file', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
    }

    public function test_all_never_puts_performance_in_a_storage_named_by_storage(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useStandIns();
        $this->holdPerformance('elasticsearch', 'database');

        $this->artisan('elastic-audit:install', ['--all' => true, '--storage' => ['elasticsearch'], '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame('database', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
    }

    public function test_all_leaves_performance_out_when_no_installed_storage_can_hold_it(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useInstallers(new StandInInstaller('database', 'Database'));

        $this->artisan('elastic-audit:install', ['--all' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('--metrics-driver')
            ->assertSuccessful();

        $this->assertSame([], $this->composer()->runs);
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_METRICS_ENABLED', $this->env('.env'));
    }

    public function test_all_with_a_metrics_driver_sets_performance_up_there(): void
    {
        $this->useInstallers(new StandInInstaller('database', 'Database'));

        $this->artisan('elastic-audit:install', ['--all' => true, '--metrics-driver' => 'database', '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame([[['tsitsishvili/audit-database'], 'global']], $this->composer()->runs);
        $this->assertContains('--metrics-driver=database', $this->secondRun()->runs[0][0]);
    }

    public function test_all_passes_the_metrics_driver_through_a_fetch_made_for_a_log(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--all' => true, '--metrics-driver' => 'file', '--http-driver' => 'database', '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame([[['tsitsishvili/audit-database', 'tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
        $this->assertContains('--metrics-driver=file', $this->secondRun()->runs[0][0]);
    }

    public function test_storage_survives_the_fetch_when_only_performance_uses_it(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useInstallers();
        $options = ['--http' => true, '--metrics' => true, '--metrics-driver' => 'database', '--storage' => ['database'], '--no-interaction' => true];

        $this->artisan('elastic-audit:install', $options)->assertSuccessful();

        $this->assertSame(
            [[['--http', '--metrics', '--metrics-driver=database', '--storage=database', '--after-fetch=options'], false]],
            $this->secondRun()->runs,
        );

        [$database] = $this->useInstallers(new StandInInstaller('database', 'Database'));
        $this->holdPerformance('database');

        $this->artisan('elastic-audit:install', $options + ['--after-fetch' => 'options'])
            ->doesntExpectOutputToContain('Database is installed but not used')
            ->assertSuccessful();

        $this->assertSame([['metrics']], $database->setUps);
        $this->assertSame('database', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
        $this->assertArrayNotHasKey('HTTP_LOGS_DRIVER', $this->env('.env'));
    }

    public function test_storage_survives_the_fetch_when_one_of_two_logs_uses_it(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--activity' => true, '--http' => true, '--http-driver' => 'database', '--storage' => ['database'], '--no-interaction' => true])
            ->assertSuccessful();

        // Without --storage the second run would store the activity logs in the database too.
        $this->assertSame(
            [[['--activity', '--http', '--http-driver=database', '--storage=database', '--after-fetch=options'], false]],
            $this->secondRun()->runs,
        );
    }

    public function test_performance_follows_a_log_configured_for_a_storage_that_is_not_installed(): void
    {
        $this->useInstallers();

        foreach (['activity_logs.driver', 'http_logs.driver'] as $key) {
            config(['activity_logs.driver' => 'elasticsearch', 'http_logs.driver' => 'elasticsearch']);
            config([$key => 'database']);
            $this->composer()->runs = [];

            $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])->assertSuccessful();

            $this->assertSame([[['tsitsishvili/audit-database'], 'global']], $this->composer()->runs, $key);
        }
    }

    public function test_storage_alone_does_not_take_performance(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--storage' => ['database'], '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame([[['tsitsishvili/elastic-audit', 'tsitsishvili/audit-database'], 'global']], $this->composer()->runs);
        $this->assertSame(
            [[['--metrics', '--metrics-driver=elasticsearch', '--storage=database', '--after-fetch=options'], false]],
            $this->secondRun()->runs,
        );
    }

    public function test_performance_follows_a_log_to_a_storage_that_storage_also_names(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useStandIns();
        $this->holdPerformance('elasticsearch', 'database');

        $this->artisan('elastic-audit:install', ['--activity' => true, '--activity-driver' => 'database', '--metrics' => true, '--storage' => ['database'], '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame('database', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
    }

    public function test_all_sets_performance_up_for_an_applications_own_metrics_store(): void
    {
        $this->skipWithoutEnvWriter();
        config(['elastic_audit_metrics.driver' => 'memory']);
        $this->useInstallers();
        $this->holdPerformance('memory');

        $this->artisan('elastic-audit:install', ['--all' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame('true', $this->env('.env')['ELASTIC_AUDIT_METRICS_ENABLED']);
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_METRICS_DRIVER', $this->env('.env'));
        $this->assertSame([], $this->composer()->runs);
    }

    public function test_all_honours_the_metrics_driver_when_performance_is_included(): void
    {
        $this->useInstallers(new StandInInstaller('elasticsearch', 'Elasticsearch'));
        $this->holdPerformance('elasticsearch');

        $this->artisan('elastic-audit:install', ['--all' => true, '--metrics-driver' => 'file', '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame([[['tsitsishvili/audit-file'], 'global']], $this->composer()->runs);
    }

    public function test_performance_follows_a_log_storage_that_is_fetched_in_the_same_run(): void
    {
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--activity' => true, '--activity-driver' => 'database', '--metrics' => true, '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame([[['tsitsishvili/audit-database'], 'global']], $this->composer()->runs);
        $this->assertContains('--metrics-driver=database', $this->secondRun()->runs[0][0]);
    }

    public function test_a_named_log_storage_leaves_no_storage_question_for_performance(): void
    {
        $this->useInstallers();

        // An unexpected question fails the test.
        $this->artisan('elastic-audit:install', ['--activity' => true, '--activity-driver' => 'database', '--metrics' => true])
            ->assertSuccessful();

        $this->assertSame([[['tsitsishvili/audit-database'], 'global']], $this->composer()->runs);
    }

    public function test_a_stale_storage_is_not_offered_beside_one_that_can_hold_performance(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useStandIns();
        $this->holdPerformance('elasticsearch');

        // An unexpected question fails the test.
        $this->artisan('elastic-audit:install', ['--metrics' => true])->assertSuccessful();

        $this->assertSame('elasticsearch', $this->env('.env')['ELASTIC_AUDIT_METRICS_DRIVER']);
        $this->assertSame([], $this->composer()->runs);
    }

    public function test_the_metrics_driver_option_overrides_a_set_driver_without_a_store(): void
    {
        config(['elastic_audit_metrics.driver' => 'memory']);
        $this->useInstallers();

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--metrics-driver' => 'database', '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame([[['tsitsishvili/audit-database'], 'global']], $this->composer()->runs);
    }

    public function test_a_metrics_driver_outside_the_catalog_without_a_store_fails(): void
    {
        $this->useInstallers(new StandInInstaller('custom', 'Custom'));

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--metrics-driver' => 'custom', '--no-interaction' => true])
            ->expectsOutput('The [custom] storage driver cannot store performance data. Name another storage with --metrics-driver, or leave out --metrics and --profiles.')
            ->assertExitCode(1);

        $this->assertSame([], $this->composer()->runs);
        $this->assertSame("APP_NAME=shop\n", file_get_contents($this->directory.'/.env'));
    }

    public function test_an_applications_own_metrics_store_is_left_alone(): void
    {
        $this->skipWithoutEnvWriter();
        config(['elastic_audit_metrics.driver' => 'memory']);
        [$database] = $this->useInstallers(new StandInInstaller('database', 'Database'));
        $this->holdPerformance('memory');

        // An unexpected question fails the test.
        $this->artisan('elastic-audit:install', ['--metrics' => true])->assertSuccessful();

        $this->assertSame('true', $this->env('.env')['ELASTIC_AUDIT_METRICS_ENABLED']);
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_METRICS_DRIVER', $this->env('.env'));
        $this->assertSame([], $database->setUps);
        $this->assertSame([], $this->composer()->runs);
    }

    private function storeActivityInDatabase(): void
    {
        config(['activity_logs.driver' => 'database']);
        $this->app->make(AuditStores::class)->extend(AuditStores::ACTIVITY, 'database', static fn (): InMemoryActivityLogStore => new InMemoryActivityLogStore);
    }

    /**
     * Register an Elasticsearch and a Database stand-in as the tagged storage installers, in that order.
     *
     * @return array{StandInInstaller, StandInInstaller}
     */
    private function useStandIns(bool $wantsHealth = false): array
    {
        return $this->useInstallers(
            new StandInInstaller('elasticsearch', 'Elasticsearch', $wantsHealth),
            new StandInInstaller('database', 'Database', $wantsHealth),
        );
    }
}
