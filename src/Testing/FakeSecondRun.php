<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing;

use Symfony\Component\Console\Output\OutputInterface;
use Tsitsishvili\ElasticAudit\Console\Install\SecondRun;

/**
 * Records the second installer run instead of starting a process.
 */
final class FakeSecondRun extends SecondRun
{
    /** @var list<array{list<string>, bool}> each run's [arguments, interactive] */
    public array $runs = [];

    public int $exitCode = 0;

    /** Whether an interactive run has a terminal to hand over. */
    public bool $terminal = true;

    public function terminal(bool $interactive): bool
    {
        return $interactive && $this->terminal;
    }

    public function run(array $arguments, bool $interactive, string $directory, OutputInterface $output): int
    {
        $this->runs[] = [$arguments, $interactive];

        return $this->exitCode;
    }
}
