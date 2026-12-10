<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Actions;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogWriteApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;

final readonly class EloquentCatalogWriteApi implements CatalogWriteApi
{
    public function __construct(
        private DeleteOffer $deleteOffer,
    ) {}

    public function deleteOffersForSite(string $siteId): void
    {
        $offers = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->where('site_id', $siteId)
            ->lazyById(500);

        foreach ($offers as $offer) {
            $this->deleteOffer->execute($offer);
        }
    }
}
