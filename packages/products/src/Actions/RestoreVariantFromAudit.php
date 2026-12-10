<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\Variant;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreVariantFromAudit
{
    public function handle(Variant $variant, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($variant->isFillable($attribute)) {
                $variant->setAttribute($attribute, $value);
            }
        }

        return $variant->save();
    }
}
