<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation\Actions;

use AIArmada\Customers\Features\Segmentation\Models\CustomerGroup;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreCustomerGroupFromAudit
{
    public function handle(CustomerGroup $customerGroup, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($customerGroup->isFillable($attribute)) {
                $customerGroup->setAttribute($attribute, $value);
            }
        }

        return $customerGroup->save();
    }
}
