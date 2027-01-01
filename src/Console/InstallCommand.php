<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Illuminate\Console\Command;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Tsitsishvili\ElasticAudit\Console\Install\ComposerRequire;
use Tsitsishvili\ElasticAudit\Console\Install\RequiredPackages;
use Tsitsishvili\ElasticAudit\Console\Install\SecondRun;
use Tsitsishvili\ElasticAudit\Console\Install\StorageCatalog;
use Tsitsishvili\ElasticAudit\Contracts\Storage\StorageInstaller;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Storage\UnknownStoreDriver;
use Tsitsishvili\ElasticAudit\Support\EnvironmentFile;

use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\select;

class InstallCommand extends Command
{
    /**
     * Per feature: checklist label and hint, publish tag, .env switch and its config key, and queue config key (queues
     * are read from config at run time).
     */
    private const FEATURES = [
        'activity' => [
            'label'  => 'Activity logs',
            'hint'   => 'model changes and who made them',
            'tag'    => 'elastic-audit-activity',
            'env'    => 'ACTIVITY_LOGS_ENABLED',
            'switch' => 'activity_logs.enabled',
            'queue'  => 'activity_logs.queue',
        ],
        'http' => [
            'label'  => 'HTTP logs',
            'hint'   => 'outgoing calls and incoming callbacks',
            'tag'    => 'elastic-audit-http',
            'env'    => 'HTTP_LOGS_ENABLED',
            'switch' => 'http_logs.enabled',
            'queue'  => 'http_logs.queue',
        ],
        'metrics' => [
            'label'  => 'Performance',
            'hint'   => 'requests, queries, jobs (APM)',
            'tag'    => 'elastic-audit-metrics',
            'env'    => 'ELASTIC_AUDIT_METRICS_ENABLED',
            'switch' => 'elastic_audit_metrics.enabled',
            'queue'  => 'elastic_audit_metrics.queue',
        ],
        'profiles' => [
            'label'  => 'PHP profiles',
            'hint'   => 'part of Performance; needs Excimer or XHProf',
            'tag'    => null,
            'env'    => 'ELASTIC_AUDIT_PROFILES_ENABLED',
            'switch' => 'elastic_audit_metrics.profiles.enabled',
            'queue'  => 'elastic_audit_metrics.profiles.queue',
        ],
        'mcp' => [
            'label'  => 'MCP server',
            'hint'   => 'ask Claude/ChatGPT; needs laravel/mcp',
            'tag'    => 'elastic-audit-mcp',
            'env'    => 'ELASTIC_AUDIT_MCP_ENABLED',
            'switch' => 'elastic_audit_mcp.enabled',
            'queue'  => null,
        ],
    ];

    /**
     * Features whose storage is chosen: the subsystem their stores are registered for, the option naming the driver,
     * the question asking for it, and the driver's .env key and config key.
     */
    private const CHOSEN_STORAGE = [
        'activity' => [
            'subsystem' => AuditStores::ACTIVITY,
            'option'    => 'activity-driver',
            'question'  => 'Where should activity logs be stored?',
            'env'       => 'ACTIVITY_LOGS_DRIVER',
            'config'    => 'activity_logs.driver',
        ],
        'http' => [
            'subsystem' => AuditStores::HTTP,
            'option'    => 'http-driver',
            'question'  => 'Where should HTTP logs be stored?',
            'env'       => 'HTTP_LOGS_DRIVER',
            'config'    => 'http_logs.driver',
        ],
    ];

    /** The same for Performance, whose storage follows other rules than the logs'. PHP profiles share it. */
    private const METRICS_STORAGE = [
        'subsystem' => AuditStores::METRICS,
        'option'    => 'metrics-driver',
        'question'  => 'Where should performance data be stored?',
        'env'       => 'ELASTIC_AUDIT_METRICS_DRIVER',
        'config'    => 'elastic_audit_metrics.driver',
    ];

    /** Every feature with a driver option and setting of its own. */
    private const DRIVER_SETTINGS = self::CHOSEN_STORAGE + ['metrics' => self::METRICS_STORAGE];

    /** The driver of the Elasticsearch storage, the default when nothing else was chosen. */
    private const ELASTICSEARCH = 'elasticsearch';

    /** Features stored by the metrics driver, so offered only when a storage can hold them or can be fetched. */
    private const METRICS_FEATURES = ['metrics', 'profiles'];

    /** The "What's left" line for the health check, listed once after every storage's steps. */
    private const HEALTH = 'php artisan elastic-audit:health';

    /** Features with a dashboard (on by default), which needs the published assets. */
    private const DASHBOARD_FEATURES = ['activity', 'http', 'metrics'];

    /** Storage .env keys with these endings are written empty to .env.example. */
    private const SECRET_SUFFIXES = ['_PASSWORD', '_API_KEY', '_SECRET', '_TOKEN'];

    /** What is left to do by hand for each feature, with its guide section. Performance needs nothing. */
    private const NEXT_STEPS = [
        'activity' => 'Activity logs: add the ActivityLoggable trait to the models to log. See ACTIVITY_LOGS.md#automatic-model-logging-the-activityloggable-trait',
        'http'     => 'HTTP logs: send outgoing calls through HttpLog::make(...), put IncomingHttpLogMiddleware on callback routes and fill in the enums in app/Enums/ElasticAudit. See AUDIT_LOGS.md#logging-outgoing-requests',
        'profiles' => 'PHP profiles: install the Excimer or XHProf PHP extension. See METRICS.md#php-profiles-excimer-and-xhprof',
    ];

    protected $signature = 'elastic-audit:install
        {--all : Set up every feature}
        {--activity : Set up activity logs}
        {--http : Set up HTTP logs}
        {--metrics : Set up performance monitoring}
        {--profiles : Set up PHP profiles (adds performance monitoring)}
        {--mcp : Set up the MCP server}
        {--http-driver= : Storage for HTTP logs}
        {--activity-driver= : Storage for activity logs}
        {--metrics-driver= : Storage for performance data and PHP profiles}
        {--no-elasticsearch : Skip the Elasticsearch steps and print them instead}
        {--storage=* : Storage to install as well, without making it the default for any log}
        {--composer=global : Absolute path to the Composer binary which should be used to install packages}
        {--after-fetch= : Internal: set by the installer when it restarts itself after fetching packages}';

    protected $description = 'Set up Elastic Audit features: config files, .env and storage.';

    /** @var list<string> Storage steps not run and health problems, repeated under "What's left". */
    private array $left = [];

    /** @var array<string, string> Storage values written to .env this run. */
    private array $written = [];

    /** Whether a storage installer asked for the health report this run. */
    private bool $healthWanted = false;

    public function handle(): int
    {
        $this->left         = [];
        $this->written      = [];
        $this->healthWanted = false;
        $installers         = $this->storageInstallers();
        $offered            = $this->offeredFeatures();

        if (($unknown = $this->unknownStorage($installers)) !== null) {
            $this->error($unknown);

            return self::FAILURE;
        }

        if (array_filter(self::METRICS_FEATURES, fn (string $feature): bool => (bool) $this->option($feature) && ! in_array($feature, $offered, true)) !== []) {
            $this->error("Performance and PHP profiles need a metrics store, and nothing provides one for the [{$this->metricsDriver()}] storage driver. Name a storage with --metrics-driver, or leave out --metrics and --profiles.");

            return self::FAILURE;
        }

        $flagged = array_values(array_filter(
            $offered,
            fn (string $feature): bool => (bool) $this->option($feature)
                || ((bool) $this->option('all') && $this->allIncludes($feature, $installers)),
        ));

        if ($flagged === [] && ! $this->input->isInteractive()) {
            $this->error('Pick features with --all or '.implode('/', array_map(fn (string $feature): string => "--{$feature}", $offered)).'.');

            return self::FAILURE;
        }

        // The options of a second run after the checklist are the checklist's complete answer.
        $checklist = $flagged === [] || $this->option('after-fetch') === 'checklist';
        $features  = $this->withPerformanceForProfiles($flagged === [] ? $this->askFeatures($offered) : $flagged);
        $storages  = $this->askStorages($features, $installers);
        $drivers   = $this->chooseDrivers($features, $storages, $installers);

        if (($unusable = $this->unusableMetricsDriver($drivers['metrics'] ?? null, $installers)) !== null) {
            $this->error($unusable);

            return self::FAILURE;
        }

        $extra    = $this->extraStorages($drivers, $storages, $installers);
        $packages = $this->missingPackages($this->namedFeatures($features, $checklist), $drivers, $extra, $installers);

        // Before anything is published or written: a failed fetch leaves the application as it was, and the second run
        // inherits this process's environment, so it would not see a value written to .env now.
        if ($packages !== []) {
            // This run is the one after the fetch, and the package it brought is still too old.
            if ($this->option('after-fetch') !== null && isset($drivers['metrics']) && $this->isStale($drivers['metrics'], $installers)) {
                $package = StorageCatalog::package($drivers['metrics']);
                $this->error(
                    "{$package} is installed, but this version cannot store performance data. "
                    ."Update {$package} to a version that can, then run php artisan elastic-audit:install again.",
                );

                return self::FAILURE;
            }

            return $this->fetch(
                $packages,
                $this->secondRunArguments($features, $drivers, $extra, $installers, $checklist),
            );
        }

        $perDriver = $this->featuresPerDriver($drivers, $installers);
        // Installed for another environment: its files are published, but it is not asked for values or set up.
        $unused = $extra;
        $values = [];

        foreach (array_keys($perDriver) as $driver) {
            $values += $installers[$driver]->environment($this);
        }

        $this->publishFiles($features, [...array_keys($perDriver), ...$unused]);
        $this->writeEnvironment($features, $checklist, offered: $offered, drivers: $drivers, values: $values);

        $succeeded = true;

        foreach ($perDriver as $driver => $driverFeatures) {
            $succeeded = $installers[$driver]->setUp($this, $driverFeatures) && $succeeded;
        }

        if ($this->healthWanted && ! in_array(self::HEALTH, $this->left, true)) {
            $this->showHealth();
        }

        $this->printWhatsLeft($features, $drivers, $this->unusedStorageLines($unused, $installers));

        return $succeeded ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The features whose switch is on now; PHP profiles count only while Performance is on.
     *
     * @internal
     *
     * @return list<string>
     */
    public function enabledFeatures(): array
    {
        return array_values(array_filter(
            array_keys(self::FEATURES),
            fn (string $feature): bool => (bool) config(self::FEATURES[$feature]['switch'])
                && ($feature !== 'profiles' || (bool) config('elastic_audit_metrics.enabled')),
        ));
    }

    /**
     * The feature's name as the checklist shows it.
     *
     * @internal
     */
    public function featureLabel(string $feature): string
    {
        return self::FEATURES[$feature]['label'];
    }

    /**
     * The storage values written to .env this run; empty when .env could not be written.
     *
     * @internal
     *
     * @return array<string, string>
     */
    public function writtenEnvironment(): array
    {
        return $this->written;
    }

    /** @internal */
    public function isInteractive(): bool
    {
        return $this->input->isInteractive();
    }

    /**
     * Ask for the health report. It is shown once, after every storage setup has run, and its problems are kept for
     * "What's left"; it never changes the exit code. When a storage left steps, health is listed with them instead.
     * For storage installers.
     */
    public function runHealth(): void
    {
        $this->healthWanted = true;
    }

    /**
     * List storage steps under "What's left". For storage installers.
     *
     * @param  list<string>  $commands  Storage steps not run; health follows them, listed once after every storage's.
     */
    public function leaveCommands(array $commands): void
    {
        $this->left = [
            ...array_diff($this->left, [self::HEALTH]),
            ...array_map(fn (string $command): string => "php artisan {$command}", $commands),
            self::HEALTH,
        ];
    }

    private function showHealth(): void
    {
        $output = new BufferedOutput;
        $this->runCommand('elastic-audit:health', ['--json' => true], $output);

        foreach (json_decode($output->fetch(), true)['checks'] ?? [] as ['status' => $status, 'message' => $message]) {
            $this->line($message, ['ok' => 'info', 'error' => 'error'][$status] ?? null);

            if ($status === 'error') {
                $this->left[] = "Health: {$message}";
            }
        }
    }

    /**
     * The tagged storage installers by driver, in tag order; with none, the storage steps are skipped.
     *
     * @return array<string, StorageInstaller>
     */
    private function storageInstallers(): array
    {
        $installers = [];

        /** @var StorageInstaller $installer */
        foreach ($this->laravel->tagged('elastic-audit.installers') as $installer) {
            $installers[$installer->driver()] ??= $installer;
        }

        return $installers;
    }

    /**
     * @param  array<string, StorageInstaller>  $installers
     * @return list<string> the drivers of the installed storages, in tag order
     */
    private function installedDrivers(array $installers): array
    {
        return array_keys($installers);
    }

    /**
     * @param  array<string, StorageInstaller>  $installers
     * @return list<string> every driver the options may name: the table's, installed or not, then other installed ones
     */
    private function knownDrivers(array $installers): array
    {
        return array_values(array_unique([...StorageCatalog::drivers(), ...$this->installedDrivers($installers)]));
    }

    /**
     * The features that can be set up, in table order. Performance and PHP profiles are left out only when the metrics
     * driver is set to one that has no store and no package to fetch, and --metrics-driver names no other.
     *
     * @return list<string>
     */
    private function offeredFeatures(): array
    {
        $configured  = $this->configuredMetricsDriver();
        $performance = $configured === null
            || StorageCatalog::has($configured)
            || $this->holdsPerformance($configured)
            || $this->option(self::METRICS_STORAGE['option']) !== null;

        return array_values(array_filter(
            array_keys(self::FEATURES),
            fn (string $feature): bool => $performance || ! in_array($feature, self::METRICS_FEATURES, true),
        ));
    }

    /**
     * Whether --all sets the feature up. Performance and PHP profiles only when --metrics-driver names their storage or
     * when one that is installed already can hold them, not counting a storage that --storage names, because that is
     * meant for another environment.
     *
     * @param  array<string, StorageInstaller>  $installers
     */
    private function allIncludes(string $feature, array $installers): bool
    {
        if (! in_array($feature, self::METRICS_FEATURES, true) || $this->option(self::METRICS_STORAGE['option']) !== null) {
            return true;
        }

        // The driver in use counts without an installer too: it can be an application's own store.
        $drivers = array_diff([$this->metricsDriver(), ...$this->installedDrivers($installers)], $this->option('storage'));

        return array_filter($drivers, $this->holdsPerformance(...)) !== [];
    }

    /** Whether --all alone asks for Performance, which fetches nothing for it unless --metrics-driver is given. */
    private function performanceOnlyByAll(): bool
    {
        return $this->option('all') && ! $this->option('metrics') && ! $this->option('profiles');
    }

    private function metricsDriver(): string
    {
        return $this->laravel->make(AuditStores::class)->driver(AuditStores::METRICS);
    }

    /** The metrics driver the application set, or null when it set none. */
    private function configuredMetricsDriver(): ?string
    {
        return ((string) config(self::METRICS_STORAGE['config'])) ?: null;
    }

    /** Whether a metrics store is registered for the driver. */
    private function holdsPerformance(string $driver): bool
    {
        return $this->laravel->make(AuditStores::class)->has(AuditStores::METRICS, $driver);
    }

    /**
     * Whether performance data goes to a store without an installer, such as an application's own.
     *
     * @param  array<string, StorageInstaller>  $installers
     */
    private function hasOwnMetricsStore(array $installers): bool
    {
        return $this->holdsPerformance($this->metricsDriver()) && ! isset($installers[$this->metricsDriver()]);
    }

    /**
     * Whether the driver's storage is installed in a version that cannot hold performance data.
     *
     * @param  array<string, StorageInstaller>  $installers
     */
    private function isStale(string $driver, array $installers): bool
    {
        return isset($installers[$driver]) && ! $this->holdsPerformance($driver);
    }

    /**
     * The error for a --*-driver or --storage option that names neither an installed storage nor one that can be
     * fetched, or null.
     *
     * @param  array<string, StorageInstaller>  $installers
     */
    private function unknownStorage(array $installers): ?string
    {
        $known     = $this->knownDrivers($installers);
        $available = 'Available: '.implode(', ', $known).'.';

        foreach (self::DRIVER_SETTINGS as $feature => $storage) {
            $driver = $this->option($storage['option']);

            if ($driver !== null && ! in_array($driver, $known, true)) {
                return "Unknown storage driver [{$driver}] for {$this->featureLabel($feature)}. {$available}";
            }
        }

        foreach ($this->option('storage') as $driver) {
            if (! in_array($driver, $known, true)) {
                return "Unknown storage [{$driver}]. {$available}";
            }
        }

        return null;
    }

    /**
     * The error for a chosen metrics driver that has no store and no package that could bring one, or null.
     *
     * @param  array<string, StorageInstaller>  $installers
     */
    private function unusableMetricsDriver(?string $driver, array $installers): ?string
    {
        return $driver !== null && ! StorageCatalog::has($driver) && $this->isStale($driver, $installers)
            ? "The [{$driver}] storage driver cannot store performance data. Name another storage with --metrics-driver, or leave out --metrics and --profiles."
            : null;
    }

    /**
     * @param  list<string>  $offered
     * @return array<int|string>
     */
    private function askFeatures(array $offered): array
    {
        $features = array_intersect_key(self::FEATURES, array_flip($offered));

        return multiselect(
            label: 'Which features do you want to set up?',
            options: array_map(
                fn (array $feature): string => str_pad($feature['label'], 16).$feature['hint'],
                $features,
            ),
            default: array_values(array_intersect($this->enabledFeatures(), $offered)),
            required: 'Pick at least one feature.',
        );
    }

    /**
     * Ask which storages to install, when a storage of the table is not installed and either a chosen log feature has no
     * driver option or Performance has nowhere to go. An installed storage stays available whatever is unticked. A
     * second run never fetches, so never asks.
     *
     * @param  list<string>  $features
     * @param  array<string, StorageInstaller>  $installers
     * @return list<string> the available drivers, ticked or installed: in table order, then the other installed ones
     */
    private function askStorages(array $features, array $installers): array
    {
        $known     = $this->knownDrivers($installers);
        $installed = array_values(array_intersect($known, $this->installedDrivers($installers)));
        $logs      = array_intersect_key(self::CHOSEN_STORAGE, array_flip($features));
        $undecided = array_filter($logs, fn (array $storage): bool => $this->option($storage['option']) === null);
        $homeless  = in_array('metrics', $features, true) && $this->performanceIsHomeless($logs, $installers);

        if (
            ! $this->input->isInteractive()
            || $this->option('after-fetch') !== null
            || ($undecided === [] && ! $homeless)
            || array_diff(StorageCatalog::drivers(), $installed) === []
        ) {
            return $installed;
        }

        $options = [];

        foreach ($known as $driver) {
            $options[$driver] = $this->storageLabel($driver, $installers)
                .(isset($installers[$driver]) ? ' (installed)' : '');
        }

        $ticked = multiselect(
            label: 'Which storage do you want to install?',
            options: $options,
            default: $installed,
            required: $homeless || ($installed === [] && $this->lacksStore($undecided)) ? 'Pick at least one storage.' : false,
            hint: 'Use the space bar to select. Tick more than one to use different storage per environment.',
        );

        return array_values(array_intersect($known, [...$ticked, ...$installed]));
    }

    /**
     * Whether performance data has nowhere to go yet: no option names its storage, no installed storage can hold it now
     * or after an update, no log's option names a storage to fetch, and the application has no store of its own.
     *
     * @param  array<string, array{option: string, ...}>  $logs  entries of CHOSEN_STORAGE
     * @param  array<string, StorageInstaller>  $installers
     */
    private function performanceIsHomeless(array $logs, array $installers): bool
    {
        $named = array_filter(array_map(fn (array $storage): ?string => $this->option($storage['option']), $logs));

        return $this->option(self::METRICS_STORAGE['option']) === null
            && ! $this->hasOwnMetricsStore($installers)
            && array_filter(
                [...$this->installedDrivers($installers), ...array_values($named)],
                fn (string $driver): bool => StorageCatalog::has($driver) || $this->holdsPerformance($driver),
            ) === [];
    }

    /**
     * Whether the configured driver of one of the log features has no registered store. A store can be registered
     * without an installer, such as an application's own.
     *
     * @param  array<string, array{subsystem: string, ...}>  $logs  entries of CHOSEN_STORAGE
     */
    private function lacksStore(array $logs): bool
    {
        $stores = $this->laravel->make(AuditStores::class);

        foreach ($logs as ['subsystem' => $subsystem]) {
            if (! $stores->has($subsystem, $stores->driver($subsystem))) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, StorageInstaller>  $installers */
    private function storageLabel(string $driver, array $installers): string
    {
        return isset($installers[$driver]) ? $installers[$driver]->label() : StorageCatalog::label($driver);
    }

    /**
     * The driver of each chosen feature that stores data: its --*-driver option, else the answer to the storage
     * question, else the default. PHP profiles use the driver of Performance, which is chosen after the logs' because it
     * follows them. A feature with no option has no driver when it already uses a store of the application's own, and a
     * log also when no storage is left for it.
     *
     * @param  list<string>  $features
     * @param  list<string>  $storages  the available drivers
     * @param  array<string, StorageInstaller>  $installers
     * @return array<string, string>
     */
    private function chooseDrivers(array $features, array $storages, array $installers): array
    {
        $drivers = [];

        foreach (array_intersect_key(self::CHOSEN_STORAGE, array_flip($features)) as $feature => $storage) {
            $driver = $this->chooseDriver($storage, $storages, $installers);

            if ($driver !== null) {
                $drivers[$feature] = $driver;
            }
        }

        $metrics = $this->chooseMetricsDriver($features, $storages, $installers, $drivers);

        return $metrics === null
            ? $drivers
            : $drivers + array_fill_keys(array_values(array_intersect($features, self::METRICS_FEATURES)), $metrics);
    }

    /**
     * The storage for performance data: the option, else a storage that can hold it now or is fetched in this run, asked
     * for when there are several and the run is interactive, else an installed storage that has to be updated first. With
     * no storage at all, the configured one, else the logs', else Elasticsearch. Null when Performance is not chosen, and
     * when a store of the application's own holds the data, which is left alone.
     *
     * @param  list<string>  $features
     * @param  list<string>  $storages  the available drivers
     * @param  array<string, StorageInstaller>  $installers
     * @param  array<string, string>  $logDrivers  per chosen log feature, its storage driver
     */
    private function chooseMetricsDriver(array $features, array $storages, array $installers, array $logDrivers): ?string
    {
        if (! in_array('metrics', $features, true)) {
            return null;
        }

        if ($this->option(self::METRICS_STORAGE['option']) !== null) {
            return (string) $this->option(self::METRICS_STORAGE['option']);
        }

        if ($this->hasOwnMetricsStore($installers)) {
            return null;
        }

        $candidates = array_values(array_intersect($this->knownDrivers($installers), [...$storages, ...array_values($logDrivers)]));

        if ($this->performanceOnlyByAll()) {
            $candidates = array_values(array_diff($candidates, $this->option('storage')));
        }

        // A storage fetched in this run arrives in a version that can hold performance data.
        $ready = array_values(array_filter($candidates, fn (string $driver): bool => ! $this->isStale($driver, $installers)));

        if (count($ready) > 1 && $this->input->isInteractive()) {
            return (string) select(
                label: self::METRICS_STORAGE['question'],
                options: array_combine($ready, array_map(fn (string $driver): string => $this->storageLabel($driver, $installers), $ready)),
                default: $this->defaultMetricsDriver($ready, $installers, $logDrivers),
            );
        }

        $stale = array_values(array_filter($candidates, StorageCatalog::has(...)));

        if ($ready !== [] || $stale !== []) {
            return $this->defaultMetricsDriver($ready !== [] ? $ready : $stale, $installers, $logDrivers);
        }

        $configured = $this->configuredMetricsDriver();

        return $configured !== null && StorageCatalog::has($configured) ? $configured : $this->configuredLogStorage();
    }

    /**
     * The storage the activity logs, else the HTTP logs, are set to although it is not installed, else Elasticsearch.
     * An unset log reads as Elasticsearch, so that says nothing about where the logs go.
     */
    private function configuredLogStorage(): string
    {
        $stores = $this->laravel->make(AuditStores::class);

        foreach (self::CHOSEN_STORAGE as ['subsystem' => $subsystem]) {
            $driver = $stores->driver($subsystem);

            if ($driver !== self::ELASTICSEARCH && StorageCatalog::has($driver)) {
                return $driver;
            }
        }

        return self::ELASTICSEARCH;
    }

    /**
     * The configured driver, else the activity logs', else the HTTP logs', else the one in use without a setting, else
     * Elasticsearch, else the first candidate. That is the order at run time, so a run that moves only the HTTP logs
     * does not move performance data kept with the activity logs. As for the logs, a storage named by
     * --storage is meant for another environment, so it is a default only when it is installed and in use already, when a
     * log uses it in this one, or when nothing else is left.
     *
     * @param  non-empty-list<string>  $candidates
     * @param  array<string, StorageInstaller>  $installers
     * @param  array<string, string>  $logDrivers  per chosen log feature, its storage driver
     */
    private function defaultMetricsDriver(array $candidates, array $installers, array $logDrivers): string
    {
        $free = array_values(array_diff($candidates, $this->option('storage')));

        foreach ([$this->configuredMetricsDriver(), ...$this->logStorages($logDrivers), $this->metricsDriver()] as $driver) {
            $inUse = isset($installers[(string) $driver]) || in_array($driver, $logDrivers, true);

            if ($driver !== null && in_array($driver, $inUse ? $candidates : $free, true)) {
                return $driver;
            }
        }

        return in_array(self::ELASTICSEARCH, $free, true) ? self::ELASTICSEARCH : ($free[0] ?? $candidates[0]);
    }

    /**
     * Where the logs go after this run, activity logs first: the driver chosen in it, else the one a log uses now. An
     * unset log reads as Elasticsearch, so that one counts only when its store is registered.
     *
     * @param  array<string, string>  $logDrivers  per chosen log feature, its storage driver
     * @return list<string>
     */
    private function logStorages(array $logDrivers): array
    {
        $stores  = $this->laravel->make(AuditStores::class);
        $drivers = [];

        foreach (self::CHOSEN_STORAGE as $feature => ['subsystem' => $subsystem]) {
            $current = $stores->driver($subsystem);
            $driver  = $logDrivers[$feature] ?? ($stores->has($subsystem, $current) ? $current : null);

            if ($driver !== null) {
                $drivers[] = $driver;
            }
        }

        return $drivers;
    }

    /**
     * The option, else the answer to the question (asked only when the run is interactive and more than one storage is
     * available), else the default: the configured driver when it is available (so a re-run keeps the storage), else
     * Elasticsearch, else the first installed storage, else the first ticked one. A storage named by --storage is meant
     * for another environment, so it is a default only when it is installed and configured already, or when it is the
     * one storage ticked. Null when none is left, and when the configured driver has a store but no installer: a store
     * of the application's own is left alone.
     *
     * @param  array{subsystem: string, option: string, question: string, env: string, config: string}  $storage
     * @param  list<string>  $storages  the available drivers
     * @param  array<string, StorageInstaller>  $installers
     */
    private function chooseDriver(array $storage, array $storages, array $installers): ?string
    {
        if ($this->option($storage['option']) !== null) {
            return (string) $this->option($storage['option']);
        }

        $stores     = $this->laravel->make(AuditStores::class);
        $configured = $stores->driver($storage['subsystem']);
        $ownStore   = $stores->has($storage['subsystem'], $configured) && ! isset($installers[$configured]);

        if ($storages === [] || $ownStore) {
            return null;
        }

        // Installed storages first, in tag order, then the ticked ones.
        $candidates = array_values(array_diff(
            array_unique([...$this->installedDrivers($installers), ...$storages]),
            $this->option('storage'),
        ));
        $default = match (true) {
            isset($installers[$configured]), in_array($configured, $candidates, true) => $configured,
            in_array(self::ELASTICSEARCH, $candidates, true)                          => self::ELASTICSEARCH,
            default                                                                   => $candidates[0] ?? null,
        };

        if (count($storages) === 1 && ! isset($installers[$storages[0]])) {
            return $storages[0];
        }

        if (! $this->input->isInteractive() || count($storages) === 1) {
            return $default;
        }

        $labels = array_map(fn (string $driver): string => $this->storageLabel($driver, $installers), $storages);

        return (string) select(
            label: $storage['question'],
            options: array_combine($storages, $labels),
            default: $default,
        );
    }

    /**
     * The --storage values and the storages ticked to be installed that no chosen feature uses, each once.
     *
     * @param  array<string, string>  $drivers  per feature, its storage driver
     * @param  list<string>  $storages  the available drivers
     * @param  array<string, StorageInstaller>  $installers
     * @return list<string> in table order, then other installed drivers
     */
    private function extraStorages(array $drivers, array $storages, array $installers): array
    {
        $ticked = array_diff($storages, $this->installedDrivers($installers));

        return array_values(array_diff(
            array_intersect($this->knownDrivers($installers), [...$this->option('storage'), ...$ticked]),
            $drivers,
        ));
    }

    /**
     * The developer's own answer, as option names: the ticked features, or the feature options given. --all stays all,
     * because a second run may support more features than this one, with the packages just fetched.
     *
     * @param  list<string>  $features
     * @param  bool  $checklist  whether the features came from the checklist
     * @return list<string>
     */
    private function namedFeatures(array $features, bool $checklist): array
    {
        return $checklist ? $features : array_values(array_filter(
            ['all', ...array_keys(self::FEATURES)],
            fn (string $option): bool => (bool) $this->option($option),
        ));
    }

    /**
     * The Composer packages this run needs and does not have. The storage chosen for performance data is needed again
     * when it is installed in a version that cannot hold them, which updates it.
     *
     * @param  list<string>  $named  the developer's own answer, from namedFeatures()
     * @param  array<string, string>  $drivers  per feature, its storage driver
     * @param  list<string>  $extraStorages
     * @param  array<string, StorageInstaller>  $installers
     * @return list<string>
     */
    private function missingPackages(array $named, array $drivers, array $extraStorages, array $installers): array
    {
        $metrics   = $drivers['metrics'] ?? null;
        $installed = $this->installedDrivers($installers);

        // A second run lists a laravel/mcp that is still missing under "What's left": the check for it reads Composer's
        // installed packages, not what discovery loaded, so the "not loaded" error would point the wrong way.
        $mcpNamed = in_array('mcp', $named, true) && $this->option('after-fetch') === null;

        return RequiredPackages::for(
            storages: [...array_values($drivers), ...$extraStorages],
            installed: $metrics !== null && $this->isStale($metrics, $installers) ? array_values(array_diff($installed, [$metrics])) : $installed,
            mcpMissing: $mcpNamed && ! ElasticAuditMcp::laravelMcpSupported(),
        );
    }

    /**
     * This run's answers as options, for the run that finishes the setup. Every --storage value is among them, also one
     * that a feature uses: without it, the second run could make that storage the default for something else.
     *
     * @param  list<string>  $features
     * @param  array<string, string>  $drivers  per feature, its storage driver
     * @param  list<string>  $extraStorages  storages to install that no chosen feature uses
     * @param  array<string, StorageInstaller>  $installers
     * @param  bool  $checklist  whether the features came from the checklist
     * @return list<string>
     */
    private function secondRunArguments(array $features, array $drivers, array $extraStorages, array $installers, bool $checklist): array
    {
        $arguments = array_map(
            fn (string $option): string => "--{$option}",
            $this->namedFeatures($features, $checklist),
        );

        foreach (self::DRIVER_SETTINGS as $feature => $storage) {
            if (isset($drivers[$feature])) {
                $arguments[] = "--{$storage['option']}={$drivers[$feature]}";
            }
        }

        $storages = array_intersect($this->knownDrivers($installers), [...$this->option('storage'), ...$extraStorages]);

        // Decides which .env file the second run reads and writes.
        $environment = (string) $this->option('env');

        return [
            ...$arguments,
            ...array_map(fn (string $driver): string => "--storage={$driver}", array_values($storages)),
            ...($this->option('no-elasticsearch') ? ['--no-elasticsearch'] : []),
            ...(preg_match('/^[A-Za-z0-9_.-]+$/', $environment) === 1 ? ["--env={$environment}"] : []),
            '--after-fetch='.($checklist ? 'checklist' : 'options'),
        ];
    }

    /**
     * Require the packages, then finish in a second run: a package installed now is not loaded in this process. A run
     * that is itself the second never fetches.
     *
     * @param  list<string>  $packages
     * @param  list<string>  $secondRunArguments
     * @return int the exit code of this run
     */
    private function fetch(array $packages, array $secondRunArguments): int
    {
        if ($this->option('after-fetch') !== null) {
            $this->error(
                'Installed but not loaded: '.implode(', ', $packages).'. Check that package discovery is on for them '
                .'(extra.laravel.dont-discover in composer.json) or run php artisan package:discover, '
                .'then run php artisan elastic-audit:install again.',
            );

            return self::FAILURE;
        }

        $require  = 'composer require '.implode(' ', $packages);
        $composer = $this->laravel->make(ComposerRequire::class);

        $this->info("Installing: {$require}");

        if (! $composer->run($packages, (string) $this->option('composer'), base_path(), $this->output)) {
            $this->error(
                'composer require failed, so nothing was set up. Run it by hand, '
                .'then run php artisan elastic-audit:install again:',
            );
            $this->line("  {$require}");
            $this->line('  If composer is not on the PATH, pass --composer=/path/to/composer.phar.');

            return self::FAILURE;
        }

        $secondRun   = $this->laravel->make(SecondRun::class);
        $interactive = $this->input->isInteractive();

        if ($interactive && ! $secondRun->terminal(true)) {
            $this->warn(
                'The rest of the setup runs unattended, because no terminal can be handed to it. '
                .'Run php artisan elastic-audit:install again afterwards for the questions it skips.',
            );
        }

        $exitCode = $secondRun->run($secondRunArguments, $interactive, base_path(), $this->output);

        if ($exitCode !== self::SUCCESS) {
            $this->error('The setup did not finish. Run php artisan elastic-audit:install again to complete it.');
        }

        return $exitCode;
    }

    /**
     * The chosen features per storage that at least one of them uses, in tag order.
     *
     * @param  array<string, string>  $drivers
     * @param  array<string, StorageInstaller>  $installers
     * @return array<string, list<string>>
     */
    private function featuresPerDriver(array $drivers, array $installers): array
    {
        $perDriver = [];

        foreach (array_keys($installers) as $driver) {
            $features = array_keys($drivers, $driver, true);

            if ($features !== []) {
                $perDriver[$driver] = $features;
            }
        }

        return $perDriver;
    }

    /**
     * @param  array<int|string>  $features
     * @return list<string> in table order
     */
    private function withPerformanceForProfiles(array $features): array
    {
        if (in_array('profiles', $features, true) && ! in_array('metrics', $features, true)) {
            $features[] = 'metrics';
            $this->info('PHP profiles are part of Performance, so Performance was added.');
        }

        return array_values(array_intersect(array_keys(self::FEATURES), $features));
    }

    /**
     * Publish each storage's files (tag elastic-audit-{driver}), each feature's files and the dashboard assets.
     *
     * @param  list<string>  $features
     * @param  list<string>  $drivers  the storages the features use, and those installed for another environment
     */
    private function publishFiles(array $features, array $drivers): void
    {
        $tags = array_values(array_filter([
            ...array_map(fn (string $driver): string => 'elastic-audit-'.$driver, $drivers),
            ...array_map(fn (string $feature): ?string => self::FEATURES[$feature]['tag'], $features),
            array_intersect($features, self::DASHBOARD_FEATURES) !== [] ? 'elastic-audit-assets' : null,
        ]));

        $targets = array_merge(...array_map(
            fn (string $tag): array => array_values(ServiceProvider::pathsToPublish(null, $tag)),
            $tags,
        ));
        $existed    = array_values(array_filter($targets, 'file_exists'));
        $migrations = database_path('migrations');
        $before     = in_array($migrations, $targets, true) ? $this->migrationFiles($migrations) : null;

        $this->callSilently('vendor:publish', ['--tag' => $tags]);

        foreach (array_diff($targets, [$migrations]) as $target) {
            $this->line((in_array($target, $existed, true) ? 'Kept ' : 'Published ').Str::after($target, base_path().DIRECTORY_SEPARATOR));
        }

        if ($before !== null) {
            $this->keepOneCopyOfEachMigration($migrations, $before);
        }

        // A config file the developer already had is never edited.
        if (in_array('http', $features, true) && ! in_array(config_path('http_logs.php'), $existed, true)) {
            $this->pointHttpConfigAtPublishedEnums(config_path('http_logs.php'));
        }
    }

    /**
     * vendor:publish dates each migration it copies, so a migration the app already has, under any date, arrives again
     * under a new name. Remove those new copies, so a re-run never adds a migration twice, and list each one once.
     *
     * @param  list<string>  $before  the directory's migration files before publishing
     */
    private function keepOneCopyOfEachMigration(string $directory, array $before): void
    {
        $had = [];

        foreach ($before as $file) {
            $had[$this->withoutDate($file)] = $file;
        }

        foreach (array_diff($this->migrationFiles($directory), $before) as $file) {
            $kept = $had[$this->withoutDate($file)] ?? null;

            if ($kept !== null) {
                unlink($directory.DIRECTORY_SEPARATOR.$file);
            }

            $this->line(($kept === null ? 'Published ' : 'Kept ').Str::after($directory.DIRECTORY_SEPARATOR.($kept ?? $file), base_path().DIRECTORY_SEPARATOR));
        }
    }

    /** @return list<string> */
    private function migrationFiles(string $directory): array
    {
        return array_map('basename', glob($directory.DIRECTORY_SEPARATOR.'*.php') ?: []);
    }

    private function withoutDate(string $migration): string
    {
        return (string) preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $migration);
    }

    private function pointHttpConfigAtPublishedEnums(string $path): void
    {
        $contents = (string) file_get_contents($path);

        foreach (['provider' => 'Provider', 'event_type' => 'EventType', 'entity_type' => 'EntityType'] as $key => $enum) {
            if (is_file(app_path("Enums/ElasticAudit/{$enum}.php"))) {
                $contents = (string) preg_replace_callback(
                    "/('{$key}'\s*=>\s*)null\b/",
                    fn (array $match): string => $match[1]."\\App\\Enums\\ElasticAudit\\{$enum}::class",
                    $contents,
                    1,
                );
            }
        }

        file_put_contents($path, $contents);
    }

    /**
     * @param  list<string>  $features
     * @param  list<string>  $offered
     * @param  array<string, string>  $drivers  per feature, its storage driver
     * @param  array<string, string>  $values  the storages' env values
     */
    private function writeEnvironment(array $features, bool $checklist, array $offered, array $drivers, array $values): void
    {
        $switches = [];

        // The checklist shows every offered feature, so it writes their switches; flags only switch features on. A
        // chosen storage driver is a choice just made too, so like a switch it replaces the value .env has.
        foreach (self::FEATURES as $key => $feature) {
            if (($checklist && in_array($key, $offered, true)) || in_array($key, $features, true)) {
                $switches[$feature['env']] = in_array($key, $features, true) ? 'true' : 'false';
            }

            if (isset(self::DRIVER_SETTINGS[$key], $drivers[$key])) {
                $switches[self::DRIVER_SETTINGS[$key]['env']] = $drivers[$key];
            }
        }

        $env      = new EnvironmentFile($this->laravel->environmentFilePath());
        $parsable = $env->parsable();

        if (! $parsable) {
            $this->warn('.env could not be parsed, so it was left unchanged.');
        }

        // Keys .env already sets keep their values; empty ones (KEY="" too) are filled by overwriting. An unparsable
        // .env cannot say which keys it sets, so all of them are printed.
        $newValues = $parsable ? array_filter($values, fn (string $key): bool => ! $env->has($key), ARRAY_FILTER_USE_KEY) : $values;

        if (! $parsable || ! $env->writable()) {
            $this->info('Add these lines to .env:');

            foreach ([...$switches, ...$newValues] as $key => $value) {
                $this->line("{$key}=".(preg_match('/^[\w.:\/-]*$/', $value) === 1 ? $value : '"'.addcslashes($value, '"\\$').'"'));
            }
        } else {
            $env->write($switches, overwrite: true);
            $env->write($newValues, overwrite: true);

            $example = new EnvironmentFile($this->laravel->environmentPath().DIRECTORY_SEPARATOR.'.env.example');

            if ($example->writable()) {
                $example->write(array_merge($switches, $this->withoutSecrets($values)), overwrite: false);
            }

            $this->written = $newValues;
            $this->useWrittenSwitches($switches);
        }

        if (in_array((string) config('app.name'), ['', 'Laravel'], true)) {
            $this->warn('APP_NAME is "'.config('app.name').'". Logs are grouped by app name, so give this app its own APP_NAME.');
        }
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string> the values with secrets emptied, for .env.example
     */
    private function withoutSecrets(array $values): array
    {
        foreach (array_keys($values) as $key) {
            if (Str::endsWith($key, self::SECRET_SUFFIXES)) {
                $values[$key] = '';
            }
        }

        return $values;
    }

    /**
     * Apply the written switches and drivers to this process's config, so later steps use them.
     *
     * @param  array<string, string>  $switches
     */
    private function useWrittenSwitches(array $switches): void
    {
        foreach (self::FEATURES as $feature) {
            if (isset($switches[$feature['env']])) {
                config([$feature['switch'] => $switches[$feature['env']] === 'true']);
            }
        }

        foreach (self::DRIVER_SETTINGS as $storage) {
            if (isset($switches[$storage['env']])) {
                config([$storage['config'] => $switches[$storage['env']]]);
            }
        }
    }

    /**
     * @param  list<string>  $drivers  storages installed that nothing uses in this environment
     * @param  array<string, StorageInstaller>  $installers
     * @return list<string>
     */
    private function unusedStorageLines(array $drivers, array $installers): array
    {
        return array_map(
            fn (string $driver): string => "{$this->storageLabel($driver, $installers)} is installed but not used in "
                .'this environment: where it is wanted, set HTTP_LOGS_DRIVER, ACTIVITY_LOGS_DRIVER or '
                ."ELASTIC_AUDIT_METRICS_DRIVER to {$driver} and run php artisan elastic-audit:install.",
            $drivers,
        );
    }

    /**
     * A line for each log subsystem that is on, chosen now or enabled in config, and has no registered store. Config
     * alone misses a feature or driver chosen in a run that could not write .env, so this run's choices come first.
     *
     * @param  list<string>  $features  the chosen features
     * @param  array<string, string>  $drivers  per feature, its storage driver
     * @return list<string>
     */
    private function unstoredLogLines(array $features, array $drivers): array
    {
        $stores = $this->laravel->make(AuditStores::class);
        $lines  = [];

        foreach (self::CHOSEN_STORAGE as $feature => ['subsystem' => $subsystem, 'option' => $option]) {
            ['label' => $label, 'env' => $switch, 'switch' => $enabled] = self::FEATURES[$feature];
            $driver                                                     = $drivers[$feature] ?? $stores->driver($subsystem);

            if ((! in_array($feature, $features, true) && ! config($enabled)) || $stores->has($subsystem, $driver)) {
                continue;
            }

            // The health report may already have put it under "What's left".
            if (in_array('Health: '.UnknownStoreDriver::for($subsystem, $driver)->getMessage(), $this->left, true)) {
                continue;
            }

            $lines[] = "{$label} are on but nothing stores them: the [{$driver}] storage driver is not installed. "
                ."Run php artisan elastic-audit:install --{$feature} --{$option}=<driver> "
                ."(elasticsearch, database or file), or set {$switch}=false.";
        }

        return $lines;
    }

    /**
     * @param  list<string>  $features
     * @param  array<string, string>  $drivers  per feature, its storage driver
     * @param  list<string>  $unused  the lines for storages installed but not used
     */
    private function printWhatsLeft(array $features, array $drivers, array $unused): void
    {
        $queues = array_unique(array_map(
            fn (string $feature): string => (string) config(self::FEATURES[$feature]['queue']),
            array_filter($features, fn (string $feature): bool => self::FEATURES[$feature]['queue'] !== null),
        ));

        $lines = [
            ...$this->left,
            ...$this->unstoredLogLines($features, $drivers),
            ...$unused,
            ...($queues === [] ? [] : ['Start a queue worker: php artisan queue:work --queue='.implode(',', $queues).'. See AUDIT_LOGS.md#queues']),
            ...array_values(array_intersect_key(self::NEXT_STEPS, array_flip($features))),
        ];

        if (array_intersect($features, self::DASHBOARD_FEATURES) !== []) {
            $lines[] = 'Dashboards open only in the local environment until you set Dashboard::auth(). See AUDIT_LOGS.md#access-control';
        }

        if (in_array('mcp', $features, true)) {
            if (! ElasticAuditMcp::laravelMcpSupported()) {
                $lines[] = 'MCP server: run composer require laravel/mcp:^1.3. See MCP.md#install';
            }

            $lines[] = 'MCP server: it answers only in the local environment until you set ElasticAuditMcp::auth(). See MCP.md#who-can-use-it';
            $auth    = ElasticAuditMcp::routeAuth();

            foreach ($auth['problems'] as $problem) {
                // The health report may already have put it under "What's left".
                if (! in_array("Health: MCP: {$problem}", $this->left, true)) {
                    $lines[] = "MCP server: {$problem} See MCP.md#login-oauth-for-claude-and-chatgpt";
                }
            }

            if ($auth['problems'] === [] && $auth['guards'] !== []) {
                $lines[] = 'MCP server: people log in through the '.implode(' or ', $auth['guards']).' auth guard. Claude and ChatGPT log in over OAuth, which needs Passport. See MCP.md#login-oauth-for-claude-and-chatgpt';
            }
        }

        $this->newLine();
        $this->info("What's left:");

        foreach ($lines as $line) {
            $this->line("  - {$line}");
        }
    }
}
