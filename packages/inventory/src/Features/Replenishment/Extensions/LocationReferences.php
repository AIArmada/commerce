<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment\Extensions;

use AIArmada\Inventory\Contracts\LocationReferenceCheck;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryDemandHistory;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryReorderSuggestion;

final readonly class LocationReferences implements LocationReferenceCheck
{
    public function exists(string $locationId): bool
    {
        return InventoryDemandHistory::query()->withoutGlobalScopes()->where('location_id', $locationId)->exists()
            || InventoryReorderSuggestion::query()->withoutGlobalScopes()->where('location_id', $locationId)->exists();
    }
}
