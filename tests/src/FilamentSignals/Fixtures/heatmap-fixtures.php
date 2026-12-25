<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsPanelUser;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function filamentHeatmapProperty(string $slug, ?SignalsPanelUser $owner = null): TrackedProperty
{
    $property = TrackedProperty::query()->create([
        'name' => 'Heatmap ' . $slug,
        'slug' => $slug,
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);

    if ($owner instanceof SignalsPanelUser) {
        $property->assignOwner($owner)->save();
    }

    return $property;
}

function filamentHeatmapPoint(array $overrides = []): array
{
    return array_replace([
        'page_version' => 'home-v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1200,
        'viewport_height' => 800,
        'document_width' => 1200,
        'document_height' => 1800,
        'scroll_x' => 0,
        'scroll_y' => 900,
        'x_bp' => 5000,
        'y_bp' => 5000,
        'view_id' => (string) Str::uuid(),
        'rage' => false,
        'dead' => false,
    ], $overrides);
}

function filamentHeatmapReach(array $overrides = []): array
{
    return array_replace([
        'page_version' => 'home-v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1200,
        'viewport_height' => 800,
        'document_width' => 1200,
        'document_height' => 1800,
        'scroll_x' => 0,
        'scroll_y' => 900,
        'view_id' => (string) Str::uuid(),
        'reach_bp' => 9000,
    ], $overrides);
}

function filamentHeatmapGrant(TrackedProperty $property, string $subject, array $purposes = ['analytics', 'experience_recording'], ?CarbonImmutable $expiresAt = null): SignalConsent
{
    $manage = app(ManageSignalConsent::class);
    $manage->grant($property->id, $subject, $purposes, $expiresAt ?? CarbonImmutable::now()->addDay());

    return SignalConsent::query()
        ->where('tracked_property_id', $property->id)
        ->where('subject_hash', $manage->subjectHash($property->id, $subject))
        ->firstOrFail();
}

function filamentHeatmapEvent(TrackedProperty $property, SignalConsent $consent, string $eventName, array $properties, string $path = '/', ?CarbonImmutable $occurredAt = null, string $category = 'engagement'): SignalEvent
{
    return SignalEvent::query()->create([
        'tracked_property_id' => $property->id,
        'consent_id' => $consent->id,
        'event_name' => $eventName,
        'event_category' => $category,
        'occurred_at' => $occurredAt ?? CarbonImmutable::now(),
        'path' => $path,
        'properties' => $properties,
    ]);
}

function filamentHeatmapSnapshot(TrackedProperty $property, string $path = '/', string $pageVersion = 'home-v1', string $bucket = 'desktop', array $overrides = []): SignalPageSnapshot
{
    $now = CarbonImmutable::now();

    return SignalPageSnapshot::query()->create(array_replace([
        'tracked_property_id' => $property->id,
        'owner_type' => $property->owner_type,
        'owner_id' => $property->owner_id,
        'path' => $path,
        'page_version' => $pageVersion,
        'viewport_bucket' => $bucket,
        'viewport_width' => 1440,
        'viewport_height' => 900,
        'document_width' => 1440,
        'document_height' => 1800,
        'image_width' => 1440,
        'image_height' => 1800,
        'element_bounds' => [
            'hero-explore-collection' => ['x' => 100, 'y' => 200, 'width' => 300, 'height' => 100],
        ],
        'status' => PageSnapshotStatus::Ready,
        'disk' => 'signals-private',
        'storage_path' => 'owners/test/signals/page-snapshots/' . Str::uuid() . '/capture.png',
        'checksum' => str_repeat('a', 64),
        'size_bytes' => 1024,
        'attempts' => 1,
        'requested_at' => $now,
        'captured_at' => $now,
        'expires_at' => $now->addDays(30),
    ], $overrides));
}
