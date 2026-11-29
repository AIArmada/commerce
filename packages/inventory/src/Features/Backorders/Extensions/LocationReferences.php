<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Backorders\Extensions;

use AIArmada\Inventory\Contracts\LocationReferenceCheck;
use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;

final readonly class LocationReferences implements LocationReferenceCheck
{
    public function exists(string $locationId): bool
    {
        return InventoryBackorder::query()->withoutGlobalScopes()->where('location_id', $locationId)->exists();
    }
}
