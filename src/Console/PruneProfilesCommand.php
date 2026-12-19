<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Illuminate\Console\Command;
use Throwable;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

final class PruneProfilesCommand extends Command
{
    protected $signature = 'elastic-audit:profiles:prune';

    protected $description = 'Delete profile documents older than their retention_days value.';

    public function handle(AuditStores $stores): int
    {
        $driver = $stores->driver(AuditStores::PROFILES);

        if (! $stores->has(AuditStores::PROFILES, $driver)) {
            $this->info("Performance monitoring has no store for the [{$driver}] driver; nothing to prune.");

            return self::SUCCESS;
        }

        try {
            $deleted = $stores->profiles()->prune();
        } catch (Throwable $e) {
            $this->error("Failed to prune profiles: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Deleted {$deleted} records.");

        return self::SUCCESS;
    }
}
