<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\ProductComponent;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreProductComponentFromAudit
{
    public function handle(ProductComponent $productComponent, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($productComponent->isFillable($attribute)) {
                $productComponent->setAttribute($attribute, $value);
            }
        }

        return $productComponent->save();
    }
}
