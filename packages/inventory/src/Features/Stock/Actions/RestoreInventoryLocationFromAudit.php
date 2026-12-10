<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventoryLocationFromAudit
{
    public function handle(InventoryLocation $inventoryLocation, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventoryLocation->isFillable($attribute)) {
                $inventoryLocation->setAttribute($attribute, $value);
            }
        }

        return $inventoryLocation->save();
    }
}
