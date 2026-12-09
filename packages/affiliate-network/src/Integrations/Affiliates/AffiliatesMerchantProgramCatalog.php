<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Integrations\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\MerchantProgramCatalog;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;

final class AffiliatesMerchantProgramCatalog implements MerchantProgramCatalog
{
    public function __construct(private readonly MerchantCatalog $catalog) {}

    public function snapshotPayload(string $programId): ?array
    {
        return $this->catalog->snapshotById($programId)?->payload;
    }

    public function mirrorableProgramIds(int $limit): array
    {
        return $this->catalog->mirrorableProgramIds($limit);
    }
}
