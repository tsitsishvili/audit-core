<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console\Install;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

use function Illuminate\Support\artisan_binary;
use function Illuminate\Support\php_binary;

/**
 * Starts the installer again in a new PHP process, which sees the packages that were just required.
 *
 * Not final: the test kit's fake extends it.
 *
 * @internal
 */
class SecondRun
{
    /**
     * @param  list<string>  $arguments
     * @param  bool  $terminal  whether the second run has a terminal to ask questions on
     * @return list<string>
     */
    public function command(array $arguments, bool $terminal): array
    {
        $command = [php_binary(), artisan_binary(), 'elastic-audit:install', ...$arguments];

        if (! $terminal) {
            $command[] = '--no-interaction';
        }

        return $command;
    }

    /** Whether a run that is interactive itself can hand its terminal to the second run. */
    public function terminal(bool $interactive): bool
    {
        return $interactive && Process::isTtySupported();
    }

    /**
     * Without a terminal to hand over (Windows, CI) the second run is unattended.
     *
     * @param  list<string>  $arguments
     * @return int the second run's exit code, or 1 when it could not start
     */
    public function run(array $arguments, bool $interactive, string $directory, OutputInterface $output): int
    {
        $terminal = $this->terminal($interactive);

        try {
            $process = new Process($this->command($arguments, $terminal), $directory, timeout: null);
            $process->setTty($terminal);

            return $process->run(static function (string $type, string $buffer) use ($output): void {
                $output->write($buffer, false, OutputInterface::OUTPUT_RAW);
            });
        } catch (ExceptionInterface $e) {
            $output->writeln($e->getMessage(), OutputInterface::OUTPUT_RAW);

            return 1;
        }
    }
}
