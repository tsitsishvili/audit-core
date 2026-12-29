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
     * @param  list<string>  $installed  drivers whose package need not be required
     * @return list<string> table storages first, in table order, then the MCP package
     */
    public static function for(array $storages, array $installed, bool $mcpMissing): array
    {
        $packages = [];

        foreach (StorageCatalog::drivers() as $driver) {
            if (in_array($driver, $storages, true) && ! in_array($driver, $installed, true)) {
                $packages[] = StorageCatalog::package($driver);
            }
        }

        if ($mcpMissing) {
            $packages[] = StorageCatalog::MCP_PACKAGE;
        }

        return $packages;
    }
}
