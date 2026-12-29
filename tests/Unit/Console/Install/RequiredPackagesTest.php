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
            RequiredPackages::for(['file', 'elasticsearch', 'file', 'database', 'redis'], ['database'], false),
        );
        $this->assertSame([], RequiredPackages::for(['database'], ['database'], false));
    }

    public function test_the_mcp_package_follows_the_storage_packages(): void
    {
        $this->assertSame(
            ['tsitsishvili/elastic-audit', 'laravel/mcp:^1.3'],
            RequiredPackages::for(['elasticsearch'], [], true),
        );
        $this->assertSame(['laravel/mcp:^1.3'], RequiredPackages::for([], [], true));
    }
}
