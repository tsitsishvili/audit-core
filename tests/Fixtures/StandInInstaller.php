<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Fixtures;

use Tsitsishvili\ElasticAudit\Console\InstallCommand;
use Tsitsishvili\ElasticAudit\Contracts\Storage\StorageInstaller;

/**
 * A storage installer that stands in for a driver package's: it asks nothing, writes nothing and records what the
 * install command did with it.
 */
final class StandInInstaller implements StorageInstaller
{
    /** @var list<list<string>> The features of each setUp() call. */
    public array $setUps = [];

    public int $environments = 0;

    public function __construct(
        private readonly string $driver,
        private readonly string $label,
        private readonly bool $wantsHealth = false,
    ) {}

    public function setUp(InstallCommand $command, array $features): bool
    {
        $this->setUps[] = $features;

        $command->info("Set up {$this->label}: ".implode(', ', $features));

        if ($this->wantsHealth) {
            $command->runHealth();
        }

        return true;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function environment(InstallCommand $command): array
    {
        $this->environments++;

        return [];
    }
}
