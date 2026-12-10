<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Actions;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogWriteApi;

final readonly class DeleteSiteDependents
{
    public function execute(string $siteId): void
    {
        app(CatalogWriteApi::class)->deleteOffersForSite($siteId);
    }
}
