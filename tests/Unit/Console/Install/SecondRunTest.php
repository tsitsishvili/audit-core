<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Console\Install;

use PHPUnit\Framework\TestCase;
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
}
