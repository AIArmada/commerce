<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Extensions;

use AIArmada\Inventory\Contracts\LocationReferenceCheck;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerialHistory;
use Illuminate\Database\Eloquent\Builder;

final readonly class LocationReferences implements LocationReferenceCheck
{
    public function exists(string $locationId): bool
    {
        return InventoryBatch::query()->withoutGlobalScopes()->where('location_id', $locationId)->exists()
            || InventorySerial::query()->withoutGlobalScopes()->where('location_id', $locationId)->exists()
            || InventorySerialHistory::query()->withoutGlobalScopes()
                ->where(fn (Builder $query): Builder => $query->where('from_location_id', $locationId)->orWhere('to_location_id', $locationId))
                ->exists();
    }
}
