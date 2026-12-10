<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation\Actions;

use AIArmada\Customers\Features\Segmentation\Models\Segment;
use OwenIt\Auditing\Models\Audit;

final readonly class RestoreSegmentFromAudit
{
    public function handle(Segment $segment, Audit $audit, bool $old = true): bool
    {
        $values = $old ? $audit->old_values : $audit->new_values;

        if (empty($values)) {
            return false;
        }

        foreach ($values as $attribute => $value) {
            if ($segment->isFillable($attribute)) {
                $segment->setAttribute($attribute, $value);
            }
        }

        return $segment->save();
    }
}
