<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\AttributeValue;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreAttributeValueFromAudit
{
    public function handle(AttributeValue $attributeValue, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($attributeValue->isFillable($attribute)) {
                $attributeValue->setAttribute($attribute, $value);
            }
        }

        return $attributeValue->save();
    }
}
