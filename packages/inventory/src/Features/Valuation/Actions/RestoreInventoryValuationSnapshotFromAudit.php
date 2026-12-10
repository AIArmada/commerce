<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation\Actions;

use AIArmada\Inventory\Features\Valuation\Models\InventoryValuationSnapshot;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventoryValuationSnapshotFromAudit
{
    public function handle(InventoryValuationSnapshot $inventoryValuationSnapshot, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventoryValuationSnapshot->isFillable($attribute)) {
                $inventoryValuationSnapshot->setAttribute($attribute, $value);
            }
        }

        return $inventoryValuationSnapshot->save();
    }
}
