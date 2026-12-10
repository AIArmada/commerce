<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\Attribute;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreAttributeFromAudit
{
    public function handle(Attribute $record, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($record->isFillable($attribute)) {
                $record->setAttribute($attribute, $value);
            }
        }

        return $record->save();
    }
}
