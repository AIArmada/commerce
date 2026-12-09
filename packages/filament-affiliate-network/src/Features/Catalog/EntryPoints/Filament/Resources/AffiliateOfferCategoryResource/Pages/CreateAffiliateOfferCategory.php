<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferCategoryResource\Pages;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferCategoryResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateAffiliateOfferCategory extends CreateRecord
{
    protected static string $resource = AffiliateOfferCategoryResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $parentId = $data['parent_id'] ?? null;

        if (is_scalar($parentId) && (string) $parentId !== '') {
            app(CatalogApi::class)->assertCategoryExistsUnscoped((string) $parentId);

            $data['parent_id'] = (string) $parentId;
        }

        $category = app(CatalogApi::class)->createCategory($data);
        $model = static::getResource()::getModel();

        return $model::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->findOrFail($category->id);
    }
}
