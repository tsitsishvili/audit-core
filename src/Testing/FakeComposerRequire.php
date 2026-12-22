<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing;

use Symfony\Component\Console\Output\OutputInterface;
use Tsitsishvili\ElasticAudit\Console\Install\ComposerRequire;

/**
 * Records what the installer would have required instead of running Composer.
 */
final class FakeComposerRequire extends ComposerRequire
{
    /** @var list<array{list<string>, string}> each run's [packages, composer] */
    public array $runs = [];

    public bool $succeeds = true;

    public function run(array $packages, string $composer, string $directory, OutputInterface $output): bool
    {
        $this->runs[] = [$packages, $composer];

        return $this->succeeds;
    }
}
