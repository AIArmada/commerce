<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\Option;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreOptionFromAudit
{
    public function handle(Option $option, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($option->isFillable($attribute)) {
                $option->setAttribute($attribute, $value);
            }
        }

        return $option->save();
    }
}
