<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Contracts\Storage;

use Tsitsishvili\ElasticAudit\DataTransferObjects\ProfileData;

interface ProfileStore
{
    public function write(ProfileData $data): void;

    /**
     * @return array<string, mixed>|null A ProfileRecord layout plus `_id`, or null when there is no such profile.
     */
    public function find(string $profileId): ?array;

    /**
     * Deletes profiles whose retention has expired; returns the number deleted.
     */
    public function prune(): int;
}
