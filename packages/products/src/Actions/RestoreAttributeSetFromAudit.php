<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\AttributeSet;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreAttributeSetFromAudit
{
    public function handle(AttributeSet $attributeSet, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($attributeSet->isFillable($attribute)) {
                $attributeSet->setAttribute($attribute, $value);
            }
        }

        return $attributeSet->save();
    }
}
