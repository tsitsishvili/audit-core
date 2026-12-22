<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Console\Install;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Tsitsishvili\ElasticAudit\Console\Install\SecondRun;

use function Illuminate\Support\artisan_binary;
use function Illuminate\Support\php_binary;

class SecondRunTest extends TestCase
{
    public function test_the_second_run_carries_the_answers_and_goes_unattended_without_a_terminal(): void
    {
        $run = new SecondRun;

        $this->assertSame(
            [php_binary(), artisan_binary(), 'elastic-audit:install', '--http', '--http-driver=file'],
            $run->command(['--http', '--http-driver=file'], true),
        );

        $unattended = $run->command(['--http'], false);

        $this->assertSame('--no-interaction', end($unattended));
    }

    public function test_a_second_run_that_cannot_start_is_a_failure_not_an_exception(): void
    {
        $missing = sys_get_temp_dir().'/no-such-directory-'.bin2hex(random_bytes(4));
        $output  = new BufferedOutput;

        $this->assertSame(1, (new SecondRun)->run(['--http'], false, $missing, $output));
        $this->assertStringContainsString($missing, $output->fetch());
    }

    public function test_a_started_process_relays_its_output_and_returns_its_exit_code(): void
    {
        $run = new class extends SecondRun
        {
            public function command(array $arguments, bool $terminal): array
            {
                return [php_binary(), '-r', 'fwrite(STDOUT, "out"); exit(3);'];
            }
        };
        $output = new BufferedOutput;

        $this->assertSame(3, $run->run([], false, sys_get_temp_dir(), $output));
        $this->assertStringContainsString('out', $output->fetch());
    }
}
