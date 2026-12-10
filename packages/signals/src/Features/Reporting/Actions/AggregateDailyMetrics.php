<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Support\SignalCurrency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class AggregateDailyMetrics
{
    private const int BATCH_SIZE = 100;

    private const array METRIC_COLUMNS = ['unique_identities', 'unique_visitors', 'sessions', 'bounced_sessions', 'page_views', 'screen_views', 'events', 'conversions', 'converted_visitors', 'active_duration_milliseconds', 'revenue_minor', 'refunded_minor', 'currency', 'updated_at'];

    public function __construct(private DailyTelemetryRead $telemetry) {}

    public function aggregateForDate(CarbonImmutable $date, string $propertyId): SignalDailyMetric
    {
        return (new SignalDailyMetric)->getConnection()->transaction(function () use ($date, $propertyId): SignalDailyMetric {
            $row = $this->telemetry->forProperty($date, $propertyId);
            $this->persistBatch([$row]);

            return SignalDailyMetric::query()->forOwner()
                ->where('tracked_property_id', $propertyId)
                ->where('date', $date->toDateString())
                ->firstOrFail();
        });
    }

    public function aggregateForHour(CarbonImmutable $hour, string $propertyId): SignalHourlyMetric
    {
        $hour = $hour->utc()->startOfHour();

        return (new SignalHourlyMetric)->getConnection()->transaction(function () use ($hour, $propertyId): SignalHourlyMetric {
            $row = $this->telemetry->forHour($hour, $propertyId);
            $this->persistHours([$hour->toIso8601String() => $row]);

            return SignalHourlyMetric::query()->forOwner()->where('tracked_property_id', $propertyId)->where('hour_start', $hour)->firstOrFail();
        });
    }

    /**
     * @param  list<CarbonImmutable>  $days
     * @param  list<CarbonImmutable>  $hours
     */
    public function aggregateWindows(string $propertyId, array $days, array $hours): void
    {
        (new SignalDailyMetric)->getConnection()->transaction(function () use ($propertyId, $days, $hours): void {
            $rows = $this->telemetry->forWindows($propertyId, $days, $hours);

            foreach (array_chunk(array_values($rows['days']), self::BATCH_SIZE) as $batch) {
                $this->persistBatch($batch);
            }

            $this->persistHours($rows['hours']);
        });
    }

    /** @param array<string, DailyTelemetry> $rows */
    private function persistHours(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $this->assertOwnerParity(array_values($rows));
        $now = CarbonImmutable::now();
        $values = [];

        foreach ($rows as $hour => $row) {
            $values[] = [
                'id' => (string) Str::uuid7(),
                'hour_start' => CarbonImmutable::parse($hour)->utc()->startOfHour(),
                ...$this->metricValues($row),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($values, self::BATCH_SIZE) as $batch) {
            SignalHourlyMetric::query()->upsert($batch, ['tracked_property_id', 'hour_start'], self::METRIC_COLUMNS);
        }
    }

    public function aggregateRange(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (new SignalDailyMetric)->getConnection()->transaction(function () use ($from, $to): int {
            $count = 0;
            $batch = [];

            foreach ($this->telemetry->forRange($from, $to) as $row) {
                $batch[] = $row;
                $count++;

                if (count($batch) >= self::BATCH_SIZE) {
                    $this->persistBatch($batch);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $this->persistBatch($batch);
            }

            return $count;
        });
    }

    public function aggregateForOwners(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return $this->telemetry->forOwners(fn (): int => $this->aggregateRange($from, $to));
    }

    /** @param list<DailyTelemetry> $rows */
    private function persistBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $this->assertOwnerParity($rows);
        $byKey = [];

        foreach ($rows as $row) {
            $date = CarbonImmutable::parse($row->date)->toDateString();
            $byKey[$row->propertyId . '|' . $date] = ['date' => $date, ...$this->metricValues($row)];
        }

        $now = CarbonImmutable::now();
        $values = [];

        foreach ($byKey as $row) {
            $values[] = [
                'id' => (string) Str::uuid7(),
                ...$row,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        SignalDailyMetric::query()->upsert(
            $values,
            ['tracked_property_id', 'date'],
            self::METRIC_COLUMNS,
        );
    }

    /** @return array<string, int|string|null> */
    private function metricValues(DailyTelemetry $row): array
    {
        return [
            'tracked_property_id' => $row->propertyId,
            'owner_type' => $row->ownerType,
            'owner_id' => $row->ownerId,
            'unique_identities' => $row->identities,
            'unique_visitors' => $row->visitors,
            'sessions' => $row->sessions,
            'bounced_sessions' => $row->bouncedSessions,
            'page_views' => $row->pageViews,
            'screen_views' => $row->screenViews,
            'events' => $row->events,
            'conversions' => $row->conversions,
            'converted_visitors' => $row->convertedVisitors,
            'active_duration_milliseconds' => $row->activeDurationMilliseconds,
            'revenue_minor' => $row->revenueMinor,
            'refunded_minor' => $row->refundedMinor,
            'currency' => SignalCurrency::code($row->currency),
        ];
    }

    /** @param list<DailyTelemetry> $rows */
    private function assertOwnerParity(array $rows): void
    {
        if (! SignalDailyMetric::ownerScopeConfig()->enabled) {
            return;
        }

        $owner = OwnerContext::resolve();
        OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Daily metric aggregation requires owner context.');

        foreach ($rows as $row) {
            if ($owner === null) {
                if ($row->ownerType !== null || $row->ownerId !== null) {
                    throw new InvalidArgumentException('Global daily metric aggregation cannot persist owner-scoped telemetry.');
                }

                continue;
            }

            if ($row->ownerType !== $owner->getMorphClass() || (string) $row->ownerId !== (string) $owner->getKey()) {
                throw new InvalidArgumentException('Daily metric aggregation cannot persist telemetry for another owner.');
            }
        }
    }
}
