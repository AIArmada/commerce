<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\OptionValue;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreOptionValueFromAudit
{
    public function handle(OptionValue $optionValue, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($optionValue->isFillable($attribute)) {
                $optionValue->setAttribute($attribute, $value);
            }
        }

        return $optionValue->save();
    }
}
