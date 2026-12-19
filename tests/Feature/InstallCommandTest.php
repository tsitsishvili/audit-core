<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use ReflectionProperty;
use Tsitsishvili\ElasticAudit\Console\InstallCommand;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Testing\InMemoryMetricsStore;
use Tsitsishvili\ElasticAudit\Testing\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\StandInInstaller;

class InstallCommandTest extends TestCase
{
    private const ACTIVITY_STORAGE = 'Where should activity logs be stored?';

    private const STORAGE_CHOICES = ['elasticsearch' => 'Elasticsearch', 'database' => 'Database'];

    private string $directory;

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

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
            ->expectsOutput('Unknown storage driver [redis] for HTTP logs. Available: elasticsearch, database.')
            ->assertExitCode(1);

        $this->assertSame(['.env'], array_values(array_diff(scandir($this->directory), ['.', '..'])));
        $this->assertSame("APP_NAME=shop\n", file_get_contents($this->directory.'/.env'));
    }

    public function test_metrics_flags_fail_without_a_metrics_store(): void
    {
        $this->useStandIns();

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--no-interaction' => true])
            ->expectsOutput('Performance and PHP profiles need a metrics store. Install one with composer require tsitsishvili/elastic-audit, or leave out --metrics and --profiles.')
            ->assertExitCode(1);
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
            ->expectsChoice(self::ACTIVITY_STORAGE, 'database', self::STORAGE_CHOICES)
            ->expectsOutputToContain('Health ran.')
            ->assertSuccessful();

        $this->assertSame([['metrics']], $elasticsearch->setUps);
        $this->assertSame([['activity']], $database->setUps);
        $this->assertSame(1, $runs, 'one health report after both storages, not one per storage');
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
     * Register an Elasticsearch and a Database stand-in as the tagged storage installers, in that order.
     *
     * @return array{StandInInstaller, StandInInstaller}
     */
    private function useStandIns(bool $wantsHealth = false): array
    {
        $installers = [
            new StandInInstaller('elasticsearch', 'Elasticsearch', $wantsHealth),
            new StandInInstaller('database', 'Database', $wantsHealth),
        ];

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

    /** @return array<string, string|null> */
    private function env(string $file): array
    {
        return Dotenv::parse((string) file_get_contents($this->directory.'/'.$file));
    }

    private function skipWithoutEnvWriter(): void
    {
        if (! method_exists(Env::class, 'writeVariables')) {
            $this->markTestSkipped('Env::writeVariables needs Laravel 12.15+');
        }
    }
}
