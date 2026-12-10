<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Actions;

use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventoryBatchFromAudit
{
    public function handle(InventoryBatch $inventoryBatch, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventoryBatch->isFillable($attribute)) {
                $inventoryBatch->setAttribute($attribute, $value);
            }
        }

        return $inventoryBatch->save();
    }
}
