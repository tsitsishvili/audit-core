<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

use Tsitsishvili\ElasticAudit\Console\Install\StorageCatalog;
use Tsitsishvili\ElasticAudit\Contracts\FunctionProfiler;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

/**
 * The storage-independent checks of performance monitoring (APM): that a metrics store exists,
 * that the queues, capture, trace and profile settings are valid, and that a profiler extension is
 * loaded. A metrics driver's own health check covers where metrics are written.
 */
final class MetricsHealth
{
    public static function check(HealthReport $report, FunctionProfiler $profiler, AuditStores $stores): void
    {
        if (! (bool) config('elastic_audit_metrics.enabled', false)) {
            return;
        }

        $driver = $stores->driver(AuditStores::METRICS);

        if (! Apm::available()) {
            $report->error(self::missingStore($stores, $driver));
        } else {
            self::reportUnchosenDriver($report, $stores, $driver);

            if ($driver !== 'elasticsearch') {
                // The Elasticsearch health check runs these itself, so running them here would repeat them.
                self::checkQueues($report);
            }
        }

        $batchSize = filter_var(config('elastic_audit_metrics.batch_size', 100), FILTER_VALIDATE_INT);

        if ($batchSize === false || $batchSize < 1 || $batchSize > 10000) {
            $report->error('Metrics: batch_size must be an integer between 1 and 10000.');
        }

        foreach ([
            'http', 'queries', 'jobs', 'queue_publish', 'commands', 'scheduled_tasks',
            'outgoing_http', 'functions', 'redis', 'cache', 'mail', 'notifications',
        ] as $category) {
            $categoryEnabled = config("elastic_audit_metrics.capture.{$category}.enabled", true);

            if (! is_bool($categoryEnabled)) {
                $report->error("Metrics capture: {$category}.enabled must be a boolean.");

                continue;
            }

            if (! $categoryEnabled) {
                $report->info("Metrics capture: {$category} disabled.");

                continue;
            }

            $rate = filter_var(
                config("elastic_audit_metrics.capture.{$category}.sample_rate", 1.0),
                FILTER_VALIDATE_FLOAT,
            );
            $minimum = filter_var(
                config("elastic_audit_metrics.capture.{$category}.min_duration_ms", 0),
                FILTER_VALIDATE_FLOAT,
            );

            if ($rate === false || $rate < 0 || $rate > 1) {
                $report->error("Metrics capture: {$category}.sample_rate must be between 0 and 1.");
            }

            if ($minimum === false || $minimum < 0) {
                $report->error("Metrics capture: {$category}.min_duration_ms must be zero or greater.");
            }
        }

        $statementBytes = self::validateInteger(
            config('elastic_audit_metrics.capture.queries.max_statement_bytes', 4096),
        );

        if ($statementBytes === false || $statementBytes < 1 || $statementBytes > 1_048_576) {
            $report->error('Metrics capture: queries.max_statement_bytes must be between 1 and 1048576.');
        }

        foreach ([
            'queries.include_statement',
            'outgoing_http.include_path',
            'scheduled_tasks.include_description',
        ] as $option) {
            if (! is_bool(config("elastic_audit_metrics.capture.{$option}"))) {
                $report->error("Metrics capture: {$option} must be a boolean.");
            }
        }

        foreach ([
            'outgoing_http.exclude_hosts',
            'http.exclude_paths',
            'jobs.exclude',
            'commands.exclude',
        ] as $list) {
            if (! self::isStringList(config("elastic_audit_metrics.capture.{$list}", []))) {
                $report->error("Metrics capture: {$list} must contain only strings.");
            }
        }

        foreach (['honor_incoming_sampled', 'propagate_http', 'propagate_queue'] as $option) {
            if (! is_bool(config("elastic_audit_metrics.trace.{$option}"))) {
                $report->error("Metrics trace: {$option} must be a boolean.");
            }
        }

        if ((bool) config('elastic_audit_metrics.profiles.enabled', true)) {
            $extension = config('elastic_audit_metrics.profiles.driver', 'auto');

            if (! is_string($extension) || ! in_array($extension, ['auto', 'excimer', 'xhprof'], true)) {
                $report->error('Profiles: driver must be auto, excimer, or xhprof.');
            }

            $sampleRate = filter_var(config('elastic_audit_metrics.profiles.sample_rate', 0.01), FILTER_VALIDATE_FLOAT);

            if ($sampleRate === false || $sampleRate < 0 || $sampleRate > 1) {
                $report->error('Profiles: sample_rate must be between 0 and 1.');
            }

            $period = filter_var(config('elastic_audit_metrics.profiles.period_ms', 10.1), FILTER_VALIDATE_FLOAT);

            if ($period === false || $period <= 0 || $period > 1000) {
                $report->error('Profiles: period_ms must be greater than zero and at most 1000.');
            }

            foreach ([
                'max_depth'         => [1, 1000],
                'max_samples'       => [1, 1000000],
                'max_payload_bytes' => [1024, 16777216],
            ] as $option => [$minimum, $maximum]) {
                $value = self::validateInteger(config("elastic_audit_metrics.profiles.{$option}"));

                if ($value === false || $value < $minimum || $value > $maximum) {
                    $report->error("Profiles: {$option} must be between {$minimum} and {$maximum}.");
                }
            }

            foreach (['include_paths', 'cpu', 'memory'] as $option) {
                if (! is_bool(config("elastic_audit_metrics.profiles.{$option}"))) {
                    $report->error("Profiles: {$option} must be a boolean.");
                }
            }

            if (! $profiler->available()) {
                $report->error(
                    'Profiles: ext-excimer (recommended) or ext-xhprof is required for PHP profiling.',
                );
            } else {
                $report->success('Profiles: profiler='.$profiler->driver().'.');
            }
        }
    }

    /**
     * Says where the data goes when the application did not choose and had a choice: updating a driver can add a
     * storage that takes the data over, and nothing else would show it.
     */
    private static function reportUnchosenDriver(HealthReport $report, AuditStores $stores, string $driver): void
    {
        $others = array_diff($stores->drivers(AuditStores::METRICS), [$driver]);

        if ($others === [] || (string) config('elastic_audit_metrics.driver') !== '') {
            return;
        }

        $holdsLogs = array_filter(
            [AuditStores::ACTIVITY, AuditStores::HTTP],
            static fn (string $log): bool => $stores->driver($log) === $driver && $stores->has($log, $driver),
        ) !== [];

        $report->info(
            "Metrics: performance data goes to [{$driver}], "
            .($holdsLogs ? 'because the logs go there' : 'the default, because no log goes to a storage that can hold it')
            .' and ELASTIC_AUDIT_METRICS_DRIVER is not set. Set it to choose another storage that can hold the data: '
            .implode(', ', $others).'.',
        );
    }

    /**
     * Points at a storage that can hold the data already, else names the package of the storage already chosen, so
     * nobody is asked to install a second one: a driver that is installed for something else only needs updating.
     */
    private static function missingStore(AuditStores $stores, string $driver): string
    {
        $problem = "Performance monitoring is enabled, but the [{$driver}] driver has no metrics store";
        $ready   = $stores->drivers(AuditStores::METRICS);

        if ($ready !== []) {
            $settings = array_map(static fn (string $name): string => "ELASTIC_AUDIT_METRICS_DRIVER={$name}", $ready);

            return "{$problem}. An installed storage can hold performance data: set ".implode(' or ', $settings).'.';
        }

        if (! StorageCatalog::has($driver)) {
            $packages = array_map(
                static fn (string $name): string => StorageCatalog::package($name)." ({$name})",
                StorageCatalog::drivers(),
            );

            return "{$problem}. Set ELASTIC_AUDIT_METRICS_DRIVER to the driver of an installed storage package: "
                .implode(', ', $packages).'.';
        }

        $package = StorageCatalog::package($driver);

        foreach ([AuditStores::HTTP, AuditStores::ACTIVITY, AuditStores::PROFILES] as $subsystem) {
            if ($stores->has($subsystem, $driver)) {
                return "{$problem}: update {$package} to a version that stores performance data.";
            }
        }

        return "{$problem}. Install {$package} or set ELASTIC_AUDIT_METRICS_DRIVER.";
    }

    private static function checkQueues(HealthReport $report): void
    {
        QueuedSubsystemHealth::check(
            $report,
            'Metrics',
            'elastic_audit_metrics',
            (string) config('elastic_audit_metrics.queue', 'default'),
        );

        if ((bool) config('elastic_audit_metrics.profiles.enabled', true)) {
            QueuedSubsystemHealth::check(
                $report,
                'Profiles',
                'elastic_audit_metrics.profiles',
                (string) config('elastic_audit_metrics.profiles.queue', 'default'),
                hasBatchJob: false,
            );
        }
    }

    private static function isStringList(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                return false;
            }
        }

        return true;
    }

    private static function validateInteger(mixed $value): int|false
    {
        if (! is_int($value) && ! is_string($value)) {
            return false;
        }

        return filter_var($value, FILTER_VALIDATE_INT);
    }
}
