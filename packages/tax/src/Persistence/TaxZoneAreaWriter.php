<?php

declare(strict_types=1);

namespace AIArmada\Tax\Persistence;

use AIArmada\Tax\Models\TaxZone;
use LogicException;
use RuntimeException;

final readonly class TaxZoneAreaWriter
{
    /**
     * @param  list<string>  $areaIds
     */
    public function sync(TaxZone $zone, array $areaIds): void
    {
        $existing = [];

        foreach ($zone->areas()->get() as $area) {
            $pivot = $area->getAttribute('pivot');

            if (! $pivot instanceof TaxZoneAreaPivot) {
                throw new LogicException('Tax zone area pivot is not available.');
            }

            $areaId = (string) $pivot->getAttribute('address_area_id');
            $existing[$areaId] = $pivot;

            if (! in_array($areaId, $areaIds, true)) {
                if ($pivot->delete() === 0) {
                    throw new RuntimeException('Tax zone area removal was cancelled.');
                }
            }
        }

        foreach ($areaIds as $areaId) {
            if (isset($existing[$areaId])) {
                continue;
            }

            $pivot = $zone->areas()->newPivot([
                'tax_zone_id' => $zone->getKey(),
                'address_area_id' => $areaId,
            ]);

            if (! $pivot instanceof TaxZoneAreaPivot) {
                throw new LogicException('Tax zone area pivot is not available.');
            }

            if (! $pivot->save()) {
                throw new RuntimeException('Tax zone area save was cancelled.');
            }
        }
    }

    public function detachAll(TaxZone $zone): void
    {
        foreach ($zone->areas()->get() as $area) {
            $pivot = $area->getAttribute('pivot');

            if (! $pivot instanceof TaxZoneAreaPivot) {
                throw new LogicException('Tax zone area pivot is not available.');
            }

            if ($pivot->delete() === 0) {
                throw new RuntimeException('Tax zone area removal was cancelled.');
            }
        }
    }
}
