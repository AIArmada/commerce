<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation\Extensions;

use AIArmada\Inventory\Contracts\LocationReferenceCheck;
use AIArmada\Inventory\Features\Valuation\Models\InventoryCostLayer;
use AIArmada\Inventory\Features\Valuation\Models\InventoryValuationSnapshot;

final readonly class LocationReferences implements LocationReferenceCheck
{
    public function exists(string $locationId): bool
    {
        return InventoryCostLayer::query()->withoutGlobalScopes()->where('location_id', $locationId)->exists()
            || InventoryValuationSnapshot::query()->withoutGlobalScopes()->where('location_id', $locationId)->exists();
    }
}
