<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Actions;

use AIArmada\Promotions\Models\Promotion;
use OwenIt\Auditing\Models\Audit;

final readonly class RestorePromotionFromAudit
{
    public function handle(Promotion $promotion, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($promotion->isFillable($attribute)) {
                $promotion->setAttribute($attribute, $value);
            }
        }

        return $promotion->save();
    }
}
