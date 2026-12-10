<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\Collection;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreCollectionFromAudit
{
    public function handle(Collection $collection, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($collection->isFillable($attribute)) {
                $collection->setAttribute($attribute, $value);
            }
        }

        return $collection->save();
    }
}
