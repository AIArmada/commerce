<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Support\ProjectionWindow;

final readonly class ProcessSignalProjections
{
    public function __construct(private DailyTelemetryRead $telemetry, private AggregateDailyMetrics $metrics) {}

    /** @return array{processed: int, days: int, hours: int} */
    public function run(int $limit = 1000): array
    {
        $limit = max(1, min(5000, $limit));
        $summary = ['processed' => 0, 'days' => 0, 'hours' => 0];
        $rows = SignalProjectionWork::query()->forOwner()->orderBy('id')->limit($limit)->get(['id', 'tracked_property_id']);

        foreach ($rows->groupBy('tracked_property_id') as $propertyId => $candidates) {
            $result = (new SignalProjectionWork)->getConnection()->transaction(function () use ($propertyId, $candidates): array {
                ['timezone' => $timezone, 'cutoff' => $cutoff, 'prunedBefore' => $prunedBefore] = $this->telemetry->lockProjectionProperty((string) $propertyId);
                $work = SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)
                    ->whereKey($candidates->modelKeys())->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->get();
                $days = [];
                $hours = [];

                foreach ($work as $task) {
                    foreach ([$task->occurred_at, $task->session_started_at] as $at) {
                        if ($at === null) {
                            continue;
                        }

                        $day = ProjectionWindow::day($at, $timezone);
                        $hour = $at->utc()->startOfHour();
                        if ($day->toDateString() >= $cutoff->setTimezone($timezone)->toDateString() && ProjectionWindow::isOpen($day, $prunedBefore)) {
                            $days[$day->toDateString()] = $day;
                        }

                        if ($hour->greaterThanOrEqualTo($cutoff) && ProjectionWindow::isOpen($hour, $prunedBefore)) {
                            $hours[$hour->toIso8601String()] = $hour;
                        }
                    }
                }

                ksort($days);
                ksort($hours);

                foreach ($days as $day) {
                    $this->metrics->aggregateForDate($day, (string) $propertyId);
                }

                foreach ($hours as $hour) {
                    $this->metrics->aggregateForHour($hour, (string) $propertyId);
                }

                $processed = SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)->whereKey($work->modelKeys())->delete();

                return ['processed' => $processed, 'days' => count($days), 'hours' => count($hours)];
            }, 3);

            foreach ($result as $key => $count) {
                $summary[$key] += $count;
            }
        }

        return $summary;
    }
}
