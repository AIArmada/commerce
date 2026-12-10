<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Actions;

use AIArmada\Pricing\Models\PriceList;
use OwenIt\Auditing\Models\Audit;

final readonly class RestorePriceListFromAudit
{
    public function handle(PriceList $priceList, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($priceList->isFillable($attribute)) {
                $priceList->setAttribute($attribute, $value);
            }
        }

        return $priceList->save();
    }
}
