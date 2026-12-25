<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapQuery;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapRead;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapType;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function heatmapCohortProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create(['name' => 'Heatmap Cohort ' . $slug, 'slug' => $slug, 'currency' => 'MYR', 'timezone' => 'UTC']);
}

function heatmapCohortConfigure(TrackedProperty $property): void
{
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug, 'origin' => 'https://storefront.example', 'path' => '/', 'page_version' => 'home-v1',
    ]]);
}

function heatmapCohortConsent(TrackedProperty $property, string $subject): SignalConsent
{
    $manage = app(ManageSignalConsent::class);
    $manage->grant($property->id, $subject, ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());

    return SignalConsent::query()->where('tracked_property_id', $property->id)
        ->where('subject_hash', $manage->subjectHash($property->id, $subject))->firstOrFail();
}

function heatmapCohortSnapshot(TrackedProperty $property): SignalPageSnapshot
{
    $now = CarbonImmutable::now();

    return SignalPageSnapshot::query()->create([
        'tracked_property_id' => $property->id,
        'owner_type' => $property->owner_type,
        'owner_id' => $property->owner_id,
        'path' => '/',
        'page_version' => 'home-v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1440,
        'viewport_height' => 900,
        'document_width' => 1440,
        'document_height' => 1800,
        'image_width' => 1440,
        'image_height' => 1800,
        'element_bounds' => [
            'hero' => ['x' => 100, 'y' => 200, 'width' => 300, 'height' => 100],
            'footer' => ['x' => 0, 'y' => 1700, 'width' => 100, 'height' => 100],
        ],
        'status' => PageSnapshotStatus::Ready,
        'disk' => 'snapshots',
        'storage_path' => 'owners/test/signals/page-snapshots/' . Str::uuid() . '/image.png',
        'checksum' => str_repeat('a', 64),
        'size_bytes' => 100,
        'attempts' => 1,
        'requested_at' => $now,
        'started_at' => $now,
        'captured_at' => $now,
        'expires_at' => $now->addDays(30),
    ]);
}

function heatmapCohortReach(string $viewId, int $reachBp): array
{
    return [
        'page_version' => 'home-v1', 'viewport_bucket' => 'desktop', 'viewport_width' => 1200, 'viewport_height' => 800,
        'document_width' => 1200, 'document_height' => 3000, 'scroll_x' => 0, 'scroll_y' => 1000,
        'view_id' => $viewId, 'reach_bp' => $reachBp,
    ];
}

function heatmapCohortPoint(): array
{
    return [
        'page_version' => 'home-v1', 'viewport_bucket' => 'desktop', 'viewport_width' => 1200, 'viewport_height' => 800,
        'document_width' => 1200, 'document_height' => 1800, 'scroll_x' => 0, 'scroll_y' => 900,
        'x_bp' => 5000, 'y_bp' => 5000, 'view_id' => (string) Str::uuid(), 'rage' => false, 'dead' => false,
    ];
}

it('filters point aggregation through cohort membership and rejects incompatible segment types', function (): void {
    $property = heatmapCohortProperty('cohort-filter');
    heatmapCohortConfigure($property);
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 10; $i++) {
        $consent = heatmapCohortConsent($property, 'member-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/', 'properties' => heatmapCohortPoint(),
        ]);

        if ($i < 5) {
            SignalEvent::query()->create([
                'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
                'event_name' => 'page_view', 'event_category' => 'page_view',
                'occurred_at' => $now->subMinute(), 'path' => '/',
            ]);
        }
    }

    $cohort = SignalSegment::query()->create([
        'name' => 'Cohort members', 'slug' => 'cohort-members', 'membership_type' => 'cohort',
        'match_type' => 'all', 'lookback_days' => 30, 'minimum_events' => 1,
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'page_view']],
    ]);
    $eventSegment = SignalSegment::query()->create([
        'name' => 'Event membership', 'slug' => 'event-membership', 'membership_type' => 'event',
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'page_view']],
    ]);

    $date = $now->toDateString();
    $read = app(HeatmapRead::class);
    $unfiltered = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop));
    $filtered = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop, segmentId: $cohort->id));
    $unsupported = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop, segmentId: $eventSegment->id));

    expect($unfiltered->bins[0]->actors)->toBe(10)
        ->and($unfiltered->bins[0]->clicks)->toBe(10)
        ->and($filtered->bins[0]->actors)->toBe(5)
        ->and($filtered->bins[0]->clicks)->toBe(5)
        ->and($filtered->status)->toBe(HeatmapResultStatus::BackgroundMissing)
        ->and($unsupported->status)->toBe(HeatmapResultStatus::UnsupportedSegment)
        ->and($unsupported->bins)->toBe([]);
});

it('applies the non-disableable cohort floor to bin suppression and path/version discovery', function (): void {
    config()->set('signals.reporting.privacy.min_cohort_size', 0);
    $property = heatmapCohortProperty('cohort-floor');
    heatmapCohortConfigure($property);
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 4; $i++) {
        $consent = heatmapCohortConsent($property, 'small-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/', 'properties' => heatmapCohortPoint(),
        ]);
    }

    $date = $now->toDateString();
    $read = app(HeatmapRead::class);
    $result = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop));
    $options = $read->pages($property->id);

    expect($result->status)->toBe(HeatmapResultStatus::Suppressed)
        ->and($result->cohortMinimum)->toBe(5)
        ->and($result->bins)->toBe([])
        ->and($options)->toHaveCount(1)
        ->and($options[0]->observed)->toBeFalse();
});

it('suppresses segment bins, elements and rage/dead subcounts when the same-slice complement cohort is below the minimum', function (): void {
    $property = heatmapCohortProperty('complement-per-aggregate');
    heatmapCohortConfigure($property);
    heatmapCohortSnapshot($property);
    $now = CarbonImmutable::now();

    $point = static function (SignalConsent $consent, array $overrides) use ($property, $now): void {
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/',
            'properties' => array_replace(heatmapCohortPoint(), $overrides),
        ]);
    };

    for ($i = 0; $i < 6; $i++) {
        $consent = heatmapCohortConsent($property, 'per-aggregate-member-' . $i);
        $point($consent, ['element_key' => 'hero']);
        $point($consent, ['x_bp' => 2000, 'rage' => true, 'dead' => true, 'element_key' => 'footer']);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'page_view', 'event_category' => 'page_view',
            'occurred_at' => $now->subMinute(), 'path' => '/',
        ]);
    }

    $lone = heatmapCohortConsent($property, 'per-aggregate-lone');
    $point($lone, ['element_key' => 'hero']);

    for ($i = 0; $i < 5; $i++) {
        $consent = heatmapCohortConsent($property, 'per-aggregate-complement-' . $i);
        $point($consent, ['x_bp' => 2000, 'rage' => $i === 0, 'dead' => $i === 0, 'element_key' => 'footer']);
    }

    $segment = SignalSegment::query()->create([
        'name' => 'Per-aggregate members', 'slug' => 'per-aggregate-members', 'membership_type' => 'cohort',
        'match_type' => 'all', 'lookback_days' => 30, 'minimum_events' => 1,
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'page_view']],
    ]);

    $date = $now->toDateString();
    $read = app(HeatmapRead::class);
    $all = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop));
    $filtered = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Click, $segment->id));

    $allHeroBin = collect($all->bins)->first(static fn ($bin): bool => $bin->centerX === 728 && $bin->centerY === 904);
    expect($allHeroBin?->actors)->toBe(7)
        ->and($filtered->status)->toBe(HeatmapResultStatus::Ready)
        ->and($filtered->bins)->toHaveCount(1)
        ->and($filtered->bins[0]->clicks)->toBe(6)
        ->and($filtered->bins[0]->actors)->toBe(6)
        ->and($filtered->bins[0]->rage)->toBeNull()
        ->and($filtered->bins[0]->dead)->toBeNull()
        ->and($filtered->elements)->toHaveCount(1)
        ->and($filtered->elements[0]->key)->toBe('footer')
        ->and($filtered->elements[0]->clicks)->toBe(6)
        ->and($filtered->elements[0]->actors)->toBe(6)
        ->and($filtered->elements[0]->rage)->toBeNull()
        ->and($filtered->elements[0]->dead)->toBeNull()
        ->and($filtered->elementTotal)->toBe(1);
});

it('suppresses scroll bands when the outside-segment complement reached or unreached cohort is below the minimum', function (): void {
    $property = heatmapCohortProperty('complement-scroll-bands');
    heatmapCohortConfigure($property);
    $now = CarbonImmutable::now();

    $reach = static function (SignalConsent $consent, int $reachBp) use ($property, $now): void {
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.reach', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/',
            'properties' => heatmapCohortReach((string) Str::uuid(), $reachBp),
        ]);
    };

    for ($i = 0; $i < 6; $i++) {
        $consent = heatmapCohortConsent($property, 'scroll-band-member-' . $i);
        $reach($consent, 10000);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'page_view', 'event_category' => 'page_view',
            'occurred_at' => $now->subMinute(), 'path' => '/',
        ]);
    }

    $reach(heatmapCohortConsent($property, 'scroll-band-complement-full'), 10000);
    $reach(heatmapCohortConsent($property, 'scroll-band-complement-short'), 3000);

    for ($i = 0; $i < 5; $i++) {
        $reach(heatmapCohortConsent($property, 'scroll-band-complement-mid-' . $i), 6000);
    }

    $segment = SignalSegment::query()->create([
        'name' => 'Scroll band members', 'slug' => 'scroll-band-members', 'membership_type' => 'cohort',
        'match_type' => 'all', 'lookback_days' => 30, 'minimum_events' => 1,
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'page_view']],
    ]);

    $result = app(HeatmapRead::class)->query(new HeatmapQuery($now->toDateString(), $now->toDateString(), $property->id, '/', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Scroll, $segment->id));

    expect($result->scrollTotalViews)->toBe(6)
        ->and($result->scrollTotalActors)->toBe(6)
        ->and($result->bands)->toHaveCount(20);

    foreach ($result->bands as $index => $band) {
        if ($index < 6) {
            expect($band->suppressed)->toBeFalse()
                ->and($band->views)->toBe(6)
                ->and($band->actors)->toBe(6);
        } else {
            expect($band->suppressed)->toBeTrue()
                ->and($band->views)->toBeNull()
                ->and($band->actors)->toBeNull()
                ->and($band->reachPercent)->toBeNull();
        }
    }
});

it('filters consent-exempt heatmaps through actor-based cohort membership', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'anonymous',
        'marketing' => 'exempt',
        'identity_linkage' => 'exempt',
        'precise_location' => 'disabled',
        'experience_recording' => 'exempt',
    ]);
    $property = heatmapCohortProperty('cohort-exempt-members');
    heatmapCohortConfigure($property);
    $now = CarbonImmutable::now();
    $ingest = app(IngestSignalEvent::class);

    for ($i = 0; $i < 10; $i++) {
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/',
            'anonymous_id' => 'cohort-exempt-' . $i,
            'session_identifier' => 'cohort-exempt-session-' . $i,
            'occurred_at' => $now->toIso8601String(),
        ], false);

        if ($i < 5) {
            $ingest->handle($property, [
                'event_name' => 'product.viewed',
                'event_category' => 'page_view',
                'path' => '/',
                'anonymous_id' => 'cohort-exempt-' . $i,
                'session_identifier' => 'cohort-exempt-session-' . $i,
                'occurred_at' => $now->subMinute()->toIso8601String(),
            ], false);
        }

        $ingest->handle($property, [
            'event_name' => 'custom.engagement.heatmap.point',
            'event_category' => 'engagement',
            'path' => '/',
            'anonymous_id' => 'cohort-exempt-' . $i,
            'session_identifier' => 'cohort-exempt-session-' . $i,
            'occurred_at' => $now->toIso8601String(),
            'properties' => heatmapCohortPoint(),
        ], false);
    }

    $cohort = SignalSegment::query()->create([
        'name' => 'Exempt cohort members', 'slug' => 'exempt-cohort-members', 'membership_type' => 'cohort',
        'match_type' => 'all', 'lookback_days' => 30, 'minimum_events' => 1,
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'product.viewed']],
    ]);

    $date = $now->toDateString();
    $read = app(HeatmapRead::class);
    $unfiltered = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop));
    $filtered = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop, segmentId: $cohort->id));

    expect($unfiltered->bins)->toHaveCount(1)
        ->and($unfiltered->bins[0]->actors)->toBe(10)
        ->and($unfiltered->bins[0]->clicks)->toBe(10)
        ->and($filtered->bins)->toHaveCount(1)
        ->and($filtered->bins[0]->actors)->toBe(5)
        ->and($filtered->bins[0]->clicks)->toBe(5);
});
