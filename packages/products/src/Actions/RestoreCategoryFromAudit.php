<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\Category;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreCategoryFromAudit
{
    public function handle(Category $category, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($category->isFillable($attribute)) {
                $category->setAttribute($attribute, $value);
            }
        }

        return $category->save();
    }
}
