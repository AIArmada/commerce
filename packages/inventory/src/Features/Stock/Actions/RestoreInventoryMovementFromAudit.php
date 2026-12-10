<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventoryMovementFromAudit
{
    public function handle(InventoryMovement $inventoryMovement, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventoryMovement->isFillable($attribute)) {
                $inventoryMovement->setAttribute($attribute, $value);
            }
        }

        return $inventoryMovement->save();
    }
}
