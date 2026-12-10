<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Actions;

use AIArmada\Pricing\Models\PriceTier;
use OwenIt\Auditing\Models\Audit;

final readonly class RestorePriceTierFromAudit
{
    public function handle(PriceTier $priceTier, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($priceTier->isFillable($attribute)) {
                $priceTier->setAttribute($attribute, $value);
            }
        }

        return $priceTier->save();
    }
}
