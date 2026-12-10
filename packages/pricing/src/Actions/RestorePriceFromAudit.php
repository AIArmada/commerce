<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Actions;

use AIArmada\Pricing\Models\Price;
use OwenIt\Auditing\Models\Audit;

final readonly class RestorePriceFromAudit
{
    public function handle(Price $price, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($price->isFillable($attribute)) {
                $price->setAttribute($attribute, $value);
            }
        }

        return $price->save();
    }
}
