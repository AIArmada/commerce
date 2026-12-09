<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

interface MerchantProgramCatalog
{
    /**
     * @return array<string, mixed>|null
     */
    public function snapshotPayload(string $programId): ?array;

    /**
     * @return list<string>
     */
    public function mirrorableProgramIds(int $limit): array;
}
