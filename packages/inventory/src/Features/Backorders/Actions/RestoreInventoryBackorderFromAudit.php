<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Backorders\Actions;

use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventoryBackorderFromAudit
{
    public function handle(InventoryBackorder $backorder, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($backorder->isFillable($attribute)) {
                $backorder->setAttribute($attribute, $value);
            }
        }

        return $backorder->save();
    }
}
