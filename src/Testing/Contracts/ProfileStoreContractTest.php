<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing\Contracts;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;
use Tsitsishvili\ElasticAudit\Records\ProfileRecord;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

/**
 * The behaviour every ProfileStore driver shares. A driver's runner extends this suite, returns its store from
 * store(), and makes written or deleted profiles visible to reads in afterWrite().
 */
abstract class ProfileStoreContractTest extends TestCase
{
    public function test_written_profile_reads_back(): void
    {
        $data = LogDataFactory::profile();

        $this->store()->write($data);
        $this->afterWrite();

        $this->assertEquals(
            ProfileRecord::fromData($data) + ['_id' => $data->profileId],
            $this->store()->find($data->profileId),
        );
    }

    public function test_find_returns_null_for_a_missing_profile(): void
    {
        $this->assertNull($this->store()->find('missing-profile'));
    }

    #[Group('prune')]
    public function test_prune_deletes_only_expired_profiles(): void
    {
        $expired = LogDataFactory::profile([
            'retentionDays' => 1,
            'timestamp'     => CarbonImmutable::now('UTC')->subDays(3)->format('Y-m-d\TH:i:s.v\Z'),
        ]);
        $fresh = LogDataFactory::profile([
            'retentionDays' => 7,
            'timestamp'     => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'),
        ]);

        $this->store()->write($expired);
        $this->store()->write($fresh);
        $this->afterWrite();

        $this->assertSame(1, $this->store()->prune());

        $this->afterWrite();

        $this->assertNull($this->store()->find($expired->profileId));
        $this->assertNotNull($this->store()->find($fresh->profileId));
    }

    abstract protected function store(): ProfileStore;

    /**
     * Runs after the suite writes or prunes and before it reads. Elasticsearch refreshes its index here.
     */
    protected function afterWrite(): void {}
}
