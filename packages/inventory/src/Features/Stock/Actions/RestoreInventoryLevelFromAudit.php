<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventoryLevelFromAudit
{
    public function handle(InventoryLevel $inventoryLevel, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventoryLevel->isFillable($attribute)) {
                $inventoryLevel->setAttribute($attribute, $value);
            }
        }

        return $inventoryLevel->save();
    }
}
