<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Actions;

use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventoryAllocationFromAudit
{
    public function handle(InventoryAllocation $inventoryAllocation, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventoryAllocation->isFillable($attribute)) {
                $inventoryAllocation->setAttribute($attribute, $value);
            }
        }

        return $inventoryAllocation->save();
    }
}
