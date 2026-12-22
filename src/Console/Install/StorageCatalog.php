<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console\Install;

use InvalidArgumentException;

/**
 * The first-party storage drivers the installer offers, with their labels and Composer packages.
 *
 * Core keeps only these plain strings. It never names a driver class, and the package names
 * passed to Composer come from here and nowhere else.
 *
 * @internal
 */
final class StorageCatalog
{
    /** The package that provides the metrics store, required when the metrics store is missing. */
    public const METRICS_PACKAGE = 'tsitsishvili/elastic-audit';

    public const MCP_PACKAGE = 'laravel/mcp:^1.3';

    /** @var array<string, array{label: string, package: string}> */
    private const TABLE = [
        'elasticsearch' => ['label' => 'Elasticsearch', 'package' => 'tsitsishvili/elastic-audit'],
        'database'      => ['label' => 'Database', 'package' => 'tsitsishvili/audit-database'],
        'file'          => ['label' => 'Log files', 'package' => 'tsitsishvili/audit-file'],
    ];

    /**
     * @return list<string>
     */
    public static function drivers(): array
    {
        return array_keys(self::TABLE);
    }

    public static function has(string $driver): bool
    {
        return isset(self::TABLE[$driver]);
    }

    public static function label(string $driver): string
    {
        return self::entry($driver)['label'];
    }

    public static function package(string $driver): string
    {
        return self::entry($driver)['package'];
    }

    /**
     * @return array{label: string, package: string}
     */
    private static function entry(string $driver): array
    {
        if (! self::has($driver)) {
            throw new InvalidArgumentException("Unknown storage driver [{$driver}].");
        }

        return self::TABLE[$driver];
    }
}
