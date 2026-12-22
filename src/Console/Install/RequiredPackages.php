<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console\Install;

/**
 * Works out which Composer packages an install still needs, in the order they should be required.
 *
 * @internal
 */
final class RequiredPackages
{
    /**
     * @param  list<string>  $storages  drivers the run needs
     * @param  list<string>  $installed  drivers with a registered installer
     * @return list<string> table storages first, in table order, then the metrics package, then the MCP package
     */
    public static function for(array $storages, array $installed, bool $metricsStoreMissing, bool $mcpMissing): array
    {
        $packages = [];

        foreach (StorageCatalog::drivers() as $driver) {
            if (in_array($driver, $storages, true) && ! in_array($driver, $installed, true)) {
                $packages[] = StorageCatalog::package($driver);
            }
        }

        if ($metricsStoreMissing) {
            self::add($packages, StorageCatalog::METRICS_PACKAGE);
        }

        if ($mcpMissing) {
            self::add($packages, StorageCatalog::MCP_PACKAGE);
        }

        return $packages;
    }

    /**
     * @param  list<string>  $packages
     */
    private static function add(array &$packages, string $package): void
    {
        if (! in_array($package, $packages, true)) {
            $packages[] = $package;
        }
    }
}
