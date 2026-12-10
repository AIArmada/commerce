<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\Product;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreProductFromAudit
{
    public function handle(Product $product, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($product->isFillable($attribute)) {
                $product->setAttribute($attribute, $value);
            }
        }

        return $product->save();
    }
}
