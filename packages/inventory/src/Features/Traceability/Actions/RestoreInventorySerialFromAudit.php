<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Actions;

use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventorySerialFromAudit
{
    public function handle(InventorySerial $inventorySerial, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventorySerial->isFillable($attribute)) {
                $inventorySerial->setAttribute($attribute, $value);
            }
        }

        return $inventorySerial->save();
    }
}
