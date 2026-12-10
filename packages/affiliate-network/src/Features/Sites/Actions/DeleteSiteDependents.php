<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Actions;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogWriteApi;

final readonly class DeleteSiteDependents
{
    public function __construct(
        private CatalogWriteApi $catalog,
    ) {}

    public function execute(string $siteId): void
    {
        $this->catalog->deleteOffersForSite($siteId);
    }
}
