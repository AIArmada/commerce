<?php

declare(strict_types=1);

use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferCategoryResource;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource\RelationManagers\LinksRelationManager;
use AIArmada\FilamentAffiliateNetwork\Features\Enrollment\EntryPoints\Filament\Resources\AffiliateOfferApplicationResource;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Resources\AffiliateSiteResource;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Resources\AffiliateSiteResource\RelationManagers\StatementsRelationManager;

test('exposes affiliate network catalog, enrollment and site resource routes and relations', function (): void {
    expect(AffiliateOfferCategoryResource::getPages())->toHaveKeys(['index', 'create', 'edit'])
        ->and(AffiliateOfferResource::getPages())->toHaveKeys(['index', 'create', 'edit'])
        ->and(AffiliateOfferResource::getRelations())->toContain(LinksRelationManager::class)
        ->and(AffiliateOfferApplicationResource::getPages())->toHaveKeys(['index', 'view'])
        ->and(AffiliateOfferApplicationResource::getRelations())->toBe([])
        ->and(AffiliateSiteResource::getPages())->toHaveKeys(['index', 'create', 'edit'])
        ->and(AffiliateSiteResource::getRelations())->toBe([StatementsRelationManager::class]);
});
