<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation\Actions;

use AIArmada\Inventory\Features\Valuation\Models\InventoryCostLayer;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventoryCostLayerFromAudit
{
    public function handle(InventoryCostLayer $inventoryCostLayer, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventoryCostLayer->isFillable($attribute)) {
                $inventoryCostLayer->setAttribute($attribute, $value);
            }
        }

        return $inventoryCostLayer->save();
    }
}
