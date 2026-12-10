<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment\Actions;

use AIArmada\Inventory\Features\Replenishment\Models\InventorySupplierLeadtime;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventorySupplierLeadtimeFromAudit
{
    public function handle(InventorySupplierLeadtime $inventorySupplierLeadtime, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventorySupplierLeadtime->isFillable($attribute)) {
                $inventorySupplierLeadtime->setAttribute($attribute, $value);
            }
        }

        return $inventorySupplierLeadtime->save();
    }
}
