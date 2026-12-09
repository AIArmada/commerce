<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Signals\Features\Ingestion\Api\PropertyDetails;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Support\SignalCurrency;
use Carbon\CarbonImmutable;

final readonly class ReadTelemetry implements TelemetryRead
{
    public function propertyOptions(): array
    {
        return TrackedProperty::query()->forOwner()->orderBy('name')->pluck('name', 'id')->all();
    }

    public function searchPropertyOptions(string $search): array
    {
        $query = TrackedProperty::query()->forOwner();
        LikeSearch::whereLike($query, 'name', LikeSearch::contains($search));

        return $query->orderBy('name')->limit(50)->pluck('name', 'id')->all();
    }

    public function propertyLabel(string $id): ?string
    {
        return TrackedProperty::query()->forOwner()->whereKey($id)->value('name');
    }

    public function propertyDetails(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $details = [];

        foreach (TrackedProperty::query()->whereKey($ids)->get(['id', 'name', 'currency']) as $property) {
            $details[$property->id] = new PropertyDetails($property->id, $property->name, SignalCurrency::code($property->currency));
        }

        return $details;
    }

    public function propertyTimezone(string $id): string
    {
        return TrackedProperty::query()->forOwner()->whereKey($id)->firstOrFail(['timezone'])->timezone;
    }

    public function propertyCurrency(string $id): ?string
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($id)->first(['currency']);

        return $property === null ? null : SignalCurrency::code($property->currency);
    }

    public function requirePropertyCurrency(string $id): string
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($id)->firstOrFail(['currency']);

        return SignalCurrency::code($property->currency);
    }

    public function propertyCurrencyForWrite(string $id): string
    {
        $property = SignalOwnershipGuard::ownerScopingEnabled()
            ? SignalOwnershipGuard::findPropertyOrFail($id, SignalOwnershipGuard::resolveOwnerOrFail('write signal property telemetry'))
            : SignalOwnershipGuard::findPropertyUnscopedOrFail($id);

        return SignalCurrency::code($property->currency);
    }

    public function counts(?string $propertyId, CarbonImmutable $startAt, CarbonImmutable $endAt): array
    {
        $properties = TrackedProperty::query();
        $events = SignalEvent::query()->whereNotIn('event_name', ['custom.engagement.heatmap_click', 'custom.engagement.heatmap_scroll']);

        if ($propertyId !== null) {
            $properties->whereKey($propertyId);
            $property = (clone $properties)->firstOrFail();
            $events = ReportDateRange::forProperty($events, 'occurred_at', $startAt->toDateString(), $endAt->toDateString(), $property);
        } else {
            $events = ReportDateRange::apply($events, 'occurred_at', $startAt->toDateString(), $endAt->toDateString());
        }

        $counts = $events->toBase()
            ->selectRaw('COUNT(DISTINCT (tracked_property_id, signal_identity_id)) FILTER (WHERE signal_identity_id IS NOT NULL) AS identities')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')) AS visitors')
            ->selectRaw(ReportActor::CONVERTED_VISITORS . ' as converted_visitors')
            ->firstOrFail();

        return [
            'tracked_properties' => $properties->count(),
            'identities' => (int) $counts->identities,
            'visitors' => (int) $counts->visitors,
            'converted_visitors' => (int) $counts->converted_visitors,
        ];
    }
}
