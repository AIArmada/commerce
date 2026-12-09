<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

interface AffiliateReferenceReader
{
    public function exists(string $id): bool;

    public function ownerReference(string $id, int $connectionIdentity, bool $includeGlobal = false): ?AffiliateLifecycleReference;

    /** @return array<string, string> */
    public function options(string $search = '', int $limit = 50): array;

    /** @return array<string, string> */
    public function commercialOptions(string $search = '', int $limit = 50): array;

    public function commercialLabel(string $id): ?string;

    public function label(string $id): ?string;

    public function forOwner(string $ownerType, string $ownerId): ?AffiliateAccountSnapshot;
}
