<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\ProjectionWindow;
use AIArmada\Signals\Support\RetentionPolicy;
use AIArmada\Signals\Support\SignalCurrency;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;

final readonly class ReadDailyTelemetry implements DailyTelemetryRead
{
    public function forProperty(CarbonImmutable $date, string $propertyId): DailyTelemetry
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->sharedLock()->firstOrFail();

        if (! ProjectionWindow::isOpen(CarbonImmutable::parse($date->toDateString(), $property->timezone)->startOfDay(), $property->raw_pruned_before)) {
            throw new SignalRetentionExpired;
        }

        return $this->readChunk($date, collect([$property]))[0];
    }

    public function forHour(CarbonImmutable $hour, string $propertyId): DailyTelemetry
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->sharedLock()->firstOrFail();

        if (! ProjectionWindow::isOpen($hour->utc()->startOfHour(), $property->raw_pruned_before)) {
            throw new SignalRetentionExpired;
        }

        return $this->readChunk($hour->utc()->startOfHour(), collect([$property]), hourly: true)[0];
    }

    public function lockProjectionProperty(string $propertyId): array
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->sharedLock()->firstOrFail();
        $this->lockProperties(collect([$property]));

        return ['timezone' => $property->timezone, 'cutoff' => CarbonImmutable::now()->subDays(RetentionPolicy::days('rollups', $property->owner_type, $property->owner_id, $property->settings)), 'prunedBefore' => $property->raw_pruned_before];
    }

    public function forRange(CarbonImmutable $from, CarbonImmutable $to): iterable
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();

        foreach (TrackedProperty::query()->forOwner()->sharedLock()->lazyById(100)->chunk(100) as $properties) {
            for ($date = $from; $date->lte($to); $date = $date->addDay()) {
                $open = $properties->collect()->filter(static fn (TrackedProperty $property): bool => ProjectionWindow::isOpen(CarbonImmutable::parse($date->toDateString(), $property->timezone)->startOfDay(), $property->raw_pruned_before))->values();

                if ($open->isNotEmpty()) {
                    yield from $this->readChunk($date, $open);
                }
            }
        }
    }

    public function forOwners(Closure $callback): int
    {
        if (OwnerContext::isExplicitGlobal()) {
            return $callback();
        }

        return (int) (new OwnerBatchRunner(TrackedProperty::class, 'signals.owner'))->run($callback);
    }

    /**
     * @param  Collection<int, TrackedProperty>  $properties
     * @return list<DailyTelemetry>
     */
    private function readChunk(CarbonImmutable $date, Collection $properties, bool $hourly = false): array
    {
        $this->lockProperties($properties);
        $ids = $properties->pluck('id')->all();
        $day = $date->toDateString();

        $events = SignalEvent::query()->forOwner()->whereIn('tracked_property_id', $ids)
            ->whereRaw("event_name NOT IN ('custom.engagement.heatmap_click', 'custom.engagement.heatmap_scroll')");
        $property = $properties->count() === 1 ? $properties->first() : null;
        $events = $hourly
            ? $events->where('occurred_at', '>=', $date)->where('occurred_at', '<', $date->addHour())
            : ($property === null ? ReportDateRange::apply($events, 'occurred_at', $day, $day) : ReportDateRange::forProperty($events, 'occurred_at', $day, $day, $property));

        $currencyBindings = [];
        $currencyCases = [];

        foreach ($properties as $trackedProperty) {
            $currencyCases[] = 'WHEN CAST(? AS uuid) THEN CAST(? AS text)';
            $currencyBindings[] = $trackedProperty->id;
            $currencyBindings[] = SignalCurrency::code($trackedProperty->currency);
        }

        $currencyMatch = 'UPPER(BTRIM(currency)) = CASE tracked_property_id ' . implode(' ', $currencyCases) . ' END';

        $actors = ReportActor::groupedEvents($events->toBase())
            ->selectRaw('COUNT(*) as events')
            ->selectRaw("COUNT(*) FILTER (WHERE event_category = 'page_view') as page_views")
            ->selectRaw("COUNT(*) FILTER (WHERE event_category = 'screen_view') as screen_views")
            ->selectRaw("SUM(CASE WHEN event_category = 'conversion' THEN 1 ELSE 0 END) as conversions")
            ->selectRaw('COALESCE(SUM(active_duration_milliseconds), 0) as active_duration_milliseconds')
            ->selectRaw("COALESCE(SUM(revenue_minor) FILTER (WHERE {$currencyMatch}), 0) as revenue_minor", $currencyBindings)
            ->selectRaw("COALESCE(SUM(refunded_minor) FILTER (WHERE {$currencyMatch}), 0) as refunded_minor", $currencyBindings);

        $counts = ReportActor::countGroupedActors($actors)
            ->addSelect('tracked_property_id')
            ->selectRaw('SUM(events) AS events')
            ->selectRaw('SUM(page_views) AS page_views')
            ->selectRaw('SUM(screen_views) AS screen_views')
            ->selectRaw('SUM(conversions) AS conversions')
            ->selectRaw('SUM(active_duration_milliseconds) AS active_duration_milliseconds')
            ->selectRaw('SUM(revenue_minor) AS revenue_minor')
            ->selectRaw('SUM(refunded_minor) AS refunded_minor')
            ->groupBy('tracked_property_id')->get()->keyBy('tracked_property_id');

        $sessionQuery = SignalSession::query()->forOwner()->whereIn('tracked_property_id', $ids);
        $sessionQuery = $hourly
            ? $sessionQuery->where('started_at', '>=', $date)->where('started_at', '<', $date->addHour())
            : ($property === null ? ReportDateRange::apply($sessionQuery, 'started_at', $day, $day) : ReportDateRange::forProperty($sessionQuery, 'started_at', $day, $day, $property));
        $sessions = $sessionQuery->select('tracked_property_id')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('SUM(CASE WHEN bounced_at IS NOT NULL THEN 1 ELSE 0 END) as bounced_sessions')
            ->groupBy('tracked_property_id')->toBase()->get()->keyBy('tracked_property_id');

        $rows = [];

        foreach ($properties as $property) {
            $currency = SignalCurrency::code($property->currency);
            $count = $counts->get($property->id);
            $session = $sessions->get($property->id);

            $rows[] = new DailyTelemetry(
                propertyId: $property->id,
                date: $date->toDateString(),
                ownerType: $property->owner_type,
                ownerId: $property->owner_id === null ? null : (string) $property->owner_id,
                currency: $currency,
                identities: (int) ($count->identities ?? 0),
                visitors: (int) ($count->visitors ?? 0),
                sessions: (int) ($session->sessions ?? 0),
                bouncedSessions: (int) ($session->bounced_sessions ?? 0),
                pageViews: (int) ($count->page_views ?? 0),
                screenViews: (int) ($count->screen_views ?? 0),
                events: (int) ($count->events ?? 0),
                conversions: (int) ($count->conversions ?? 0),
                convertedVisitors: (int) ($count->converted_visitors ?? 0),
                activeDurationMilliseconds: (int) ($count->active_duration_milliseconds ?? 0),
                revenueMinor: (int) ($count->revenue_minor ?? 0),
                refundedMinor: (int) ($count->refunded_minor ?? 0),
            );
        }

        return $rows;
    }

    /** @param Collection<int, TrackedProperty> $properties */
    private function lockProperties(Collection $properties): void
    {
        $connection = (new TrackedProperty)->getConnection();

        if ($connection->transactionLevel() === 0 || $properties->isEmpty()) {
            return;
        }

        $ids = $properties->pluck('id')->sort()->values()->all();
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $connection->select("SELECT pg_advisory_xact_lock(hashtextextended('signals:projection:' || property_id, 0)) FROM unnest(ARRAY[{$placeholders}]::text[]) AS property_id ORDER BY property_id", $ids);
    }
}
