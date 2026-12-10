<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Actions;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogWriteApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;

final class EloquentCatalogWriteApi implements CatalogWriteApi
{
    public function deleteOffersForSite(string $siteId): void
    {
        $offers = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->where('site_id', $siteId)
            ->lazyById(500);

        foreach ($offers as $offer) {
            app(DeleteOffer::class)->execute($offer);
        }
    }
}
