<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Console\Install;

use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Console\Install\RequiredPackages;

class RequiredPackagesTest extends TestCase
{
    public function test_missing_table_storages_come_in_table_order_without_duplicates(): void
    {
        $this->assertSame(
            ['tsitsishvili/elastic-audit', 'tsitsishvili/audit-file'],
            RequiredPackages::for(['file', 'elasticsearch', 'file', 'database', 'redis'], ['database'], false, false),
        );
        $this->assertSame([], RequiredPackages::for(['database'], ['database'], false, false));
    }

    public function test_feature_packages_follow_and_never_repeat_a_storage_package(): void
    {
        $this->assertSame(
            ['tsitsishvili/elastic-audit', 'laravel/mcp:^1.3'],
            RequiredPackages::for(['elasticsearch'], [], true, true),
        );
        $this->assertSame(
            ['tsitsishvili/audit-file', 'tsitsishvili/elastic-audit'],
            RequiredPackages::for(['file'], [], true, false),
        );
        $this->assertSame(['laravel/mcp:^1.3'], RequiredPackages::for([], [], false, true));
    }
}
