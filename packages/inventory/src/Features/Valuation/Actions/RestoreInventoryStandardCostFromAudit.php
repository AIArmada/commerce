<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation\Actions;

use AIArmada\Inventory\Features\Valuation\Models\InventoryStandardCost;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventoryStandardCostFromAudit
{
    public function handle(InventoryStandardCost $inventoryStandardCost, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventoryStandardCost->isFillable($attribute)) {
                $inventoryStandardCost->setAttribute($attribute, $value);
            }
        }

        return $inventoryStandardCost->save();
    }
}
