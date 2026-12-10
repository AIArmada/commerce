<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment\Actions;

use AIArmada\Inventory\Features\Replenishment\Models\InventoryReorderSuggestion;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreInventoryReorderSuggestionFromAudit
{
    public function handle(InventoryReorderSuggestion $inventoryReorderSuggestion, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($inventoryReorderSuggestion->isFillable($attribute)) {
                $inventoryReorderSuggestion->setAttribute($attribute, $value);
            }
        }

        return $inventoryReorderSuggestion->save();
    }
}
