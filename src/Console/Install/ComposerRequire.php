<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console\Install;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

use function Illuminate\Support\php_binary;

/**
 * Runs `composer require` for the packages an install still needs.
 *
 * Not final: the test kit's fake extends it.
 *
 * @internal
 */
class ComposerRequire
{
    /**
     * @param  list<string>  $packages
     * @param  string  $composer  `global` for the composer on the PATH, else the path to a composer file
     * @return list<string>
     */
    public function command(array $packages, string $composer): array
    {
        $binary = $composer === 'global' ? ['composer'] : [php_binary(), $composer];

        return [...$binary, 'require', ...$packages];
    }

    /**
     * Composer's own output is passed through as it arrives.
     *
     * @param  list<string>  $packages
     * @return bool whether Composer ran and exited successfully
     */
    public function run(array $packages, string $composer, string $directory, OutputInterface $output): bool
    {
        if ($composer !== 'global' && ! is_file($composer)) {
            $output->writeln("Composer was not found at [{$composer}].", OutputInterface::OUTPUT_RAW);

            return false;
        }

        try {
            $process = new Process(
                $this->command($packages, $composer),
                $directory,
                ['COMPOSER_MEMORY_LIMIT' => '-1'],
                timeout: null,
            );

            $exitCode = $process->run(static function (string $type, string $buffer) use ($output): void {
                $output->write($buffer, false, OutputInterface::OUTPUT_RAW);
            });
        } catch (ExceptionInterface $e) {
            $output->writeln($e->getMessage(), OutputInterface::OUTPUT_RAW);

            return false;
        }

        return $exitCode === 0;
    }
}
