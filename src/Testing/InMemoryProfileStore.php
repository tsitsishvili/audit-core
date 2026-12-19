<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing;

use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ProfileData;
use Tsitsishvili\ElasticAudit\Records\ProfileRecord;

/**
 * Test double that keeps what was written.
 */
final class InMemoryProfileStore implements ProfileStore
{
    public int $pruneResult = 0;

    /** @var list<ProfileData> */
    public array $written = [];

    public function write(ProfileData $data): void
    {
        $this->written[] = $data;
    }

    public function find(string $profileId): ?array
    {
        foreach ($this->written as $data) {
            if ($data->profileId === $profileId) {
                return ProfileRecord::fromData($data) + ['_id' => $data->profileId];
            }
        }

        return null;
    }

    public function prune(): int
    {
        return $this->pruneResult;
    }
}
