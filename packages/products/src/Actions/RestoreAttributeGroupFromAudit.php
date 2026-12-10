<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\AttributeGroup;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreAttributeGroupFromAudit
{
    public function handle(AttributeGroup $attributeGroup, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($attributeGroup->isFillable($attribute)) {
                $attributeGroup->setAttribute($attribute, $value);
            }
        }

        return $attributeGroup->save();
    }
}
