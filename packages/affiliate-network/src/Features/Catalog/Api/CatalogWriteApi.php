<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Api;

interface CatalogWriteApi
{
    public function deleteOffersForSite(string $siteId): void;
}
