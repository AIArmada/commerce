<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\Signals\Features\Reporting\Api\PruneRollups;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use Carbon\CarbonImmutable;

final readonly class PruneDailyMetrics implements PruneRollups
{
    public function prune(string $propertyId, CarbonImmutable $cutoff, int $limit): int
    {
        return (new SignalDailyMetric)->getConnection()->transaction(function () use ($propertyId, $cutoff, $limit): int {
            $query = SignalDailyMetric::query()->forOwner()->where('tracked_property_id', $propertyId)
                ->where('date', '<', $cutoff->toDateString());
            $ids = (clone $query)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');

            $daily = $query->whereIn('id', $ids)->delete();
            $hourly = SignalHourlyMetric::query()->forOwner()->where('tracked_property_id', $propertyId)->where('hour_start', '<', $cutoff);
            $hourIds = (clone $hourly)->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');

            return $daily + $hourly->whereIn('id', $hourIds)->delete();
        });
    }
}
