<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Console\Install;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Tsitsishvili\ElasticAudit\Console\Install\ComposerRequire;

use function Illuminate\Support\php_binary;

class ComposerRequireTest extends TestCase
{
    public function test_global_composer_is_called_by_name_and_a_path_through_php(): void
    {
        $composer = new ComposerRequire;

        $this->assertSame(
            ['composer', 'require', 'a/b', 'c/d:^1.3'],
            $composer->command(['a/b', 'c/d:^1.3'], 'global'),
        );
        $this->assertSame(
            [php_binary(), '/opt/composer.phar', 'require', 'a/b'],
            $composer->command(['a/b'], '/opt/composer.phar'),
        );
    }

    public function test_a_composer_that_cannot_run_is_a_failure_not_an_exception(): void
    {
        $missing = sys_get_temp_dir().'/no-such-composer-'.bin2hex(random_bytes(4)).'.phar';

        $this->assertFalse((new ComposerRequire)->run(['a/b'], $missing, sys_get_temp_dir(), new BufferedOutput));
    }

    public function test_a_composer_process_that_cannot_start_is_a_failure_not_an_exception(): void
    {
        $missing = sys_get_temp_dir().'/no-such-directory-'.bin2hex(random_bytes(4));
        $output  = new BufferedOutput;

        $this->assertFalse((new ComposerRequire)->run(['a/b'], $missing.'/composer.phar', $missing, $output));
        $this->assertStringContainsString($missing, $output->fetch());
    }
}
