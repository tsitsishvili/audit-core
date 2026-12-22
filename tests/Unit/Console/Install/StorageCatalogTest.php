<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Console\Install;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Console\Install\StorageCatalog;

class StorageCatalogTest extends TestCase
{
    public function test_the_table_lists_the_three_first_party_storages_in_order(): void
    {
        $this->assertSame(['elasticsearch', 'database', 'file'], StorageCatalog::drivers());
        $this->assertSame(
            ['Elasticsearch', 'Database', 'Log files'],
            array_map(StorageCatalog::label(...), StorageCatalog::drivers()),
        );
        $this->assertSame(
            ['tsitsishvili/elastic-audit', 'tsitsishvili/audit-database', 'tsitsishvili/audit-file'],
            array_map(StorageCatalog::package(...), StorageCatalog::drivers()),
        );
        $this->assertFalse(StorageCatalog::has('redis'));
        $this->expectException(InvalidArgumentException::class);
        StorageCatalog::package('redis');
    }
}
