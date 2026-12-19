<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Illuminate\Console\Command;
use Throwable;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

final class PruneMetricsCommand extends Command
{
    protected $signature = 'elastic-audit:metrics:prune';

    protected $description = 'Delete metric documents older than their retention_days value.';

    public function handle(AuditStores $stores): int
    {
        $driver = $stores->driver(AuditStores::METRICS);

        if (! $stores->has(AuditStores::METRICS, $driver)) {
            $this->info("Performance monitoring has no store for the [{$driver}] driver; nothing to prune.");

            return self::SUCCESS;
        }

        try {
            $deleted = $stores->metrics()->prune();
        } catch (Throwable $e) {
            $this->error("Failed to prune metrics: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Deleted {$deleted} records.");

        return self::SUCCESS;
    }
}
