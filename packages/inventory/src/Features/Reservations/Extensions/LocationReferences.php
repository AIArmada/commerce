<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Extensions;

use AIArmada\Inventory\Contracts\LocationReferenceCheck;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;

final readonly class LocationReferences implements LocationReferenceCheck
{
    public function exists(string $locationId): bool
    {
        return InventoryAllocation::query()->withoutGlobalScopes()->where('location_id', $locationId)->exists();
    }
}
