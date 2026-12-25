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
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function heatmapReadProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create(['name' => 'Heatmap Read ' . $slug, 'slug' => $slug, 'currency' => 'MYR', 'timezone' => 'UTC']);
}

function heatmapReadConfigure(TrackedProperty $property, string $path = '/', string $version = 'home-v1'): void
{
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => $path,
        'page_version' => $version,
    ]]);
}

function heatmapReadConfigurePages(TrackedProperty $property, array $entries): void
{
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', array_map(static fn (array $entry): array => [
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        ...$entry,
    ], $entries));
}

function heatmapReadSnapshot(TrackedProperty $property, string $path = '/', string $version = 'home-v1', array $overrides = []): SignalPageSnapshot
{
    $now = CarbonImmutable::now();

    return SignalPageSnapshot::query()->create([
        'tracked_property_id' => $property->id,
        'owner_type' => $property->owner_type,
        'owner_id' => $property->owner_id,
        'path' => $path,
        'page_version' => $version,
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1440,
        'viewport_height' => 900,
        'document_width' => 1440,
        'document_height' => 1800,
        'image_width' => 1440,
        'image_height' => 1800,
        'element_bounds' => ['hero' => ['x' => 100, 'y' => 200, 'width' => 300, 'height' => 100]],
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
        ...$overrides,
    ]);
}

function heatmapReadConsent(TrackedProperty $property, string $subject, array $purposes = ['analytics', 'experience_recording']): SignalConsent
{
    $manage = app(ManageSignalConsent::class);
    $manage->grant($property->id, $subject, $purposes, CarbonImmutable::now()->addDay());

    return SignalConsent::query()->where('tracked_property_id', $property->id)
        ->where('subject_hash', $manage->subjectHash($property->id, $subject))->firstOrFail();
}

function heatmapReadPoint(array $overrides = []): array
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

function heatmapReadReach(int $scrollY, string $viewId, int $reachBp): array
{
    return [
        'page_version' => 'home-v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1200,
        'viewport_height' => 800,
        'document_width' => 1200,
        'document_height' => 3000,
        'scroll_x' => 0,
        'scroll_y' => $scrollY,
        'view_id' => $viewId,
        'reach_bp' => $reachBp,
    ];
}

it('aggregates point bins, elements and rage/dead maps with independent cohort gating', function (): void {
    $property = heatmapReadProperty('heatmap-read-point');
    heatmapReadConfigure($property);
    $snapshot = heatmapReadSnapshot($property);
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 5; $i++) {
        $consent = heatmapReadConsent($property, 'hero-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/',
            'properties' => heatmapReadPoint([
                'rage' => true, 'dead' => true,
                'element_key' => 'hero', 'element_x_bp' => 5000, 'element_y_bp' => 5000,
            ]),
        ]);
    }

    for ($i = 0; $i < 4; $i++) {
        $consent = heatmapReadConsent($property, 'suppressed-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/',
            'properties' => heatmapReadPoint(['x_bp' => 2000]),
        ]);
    }

    $date = $now->toDateString();
    $read = app(HeatmapRead::class);
    $click = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop));

    expect($click->status)->toBe(HeatmapResultStatus::Ready)
        ->and($click->snapshot?->id)->toBe($snapshot->id)
        ->and($click->imageWidth)->toBe(1440)
        ->and($click->imageHeight)->toBe(1800)
        ->and($click->binSize)->toBe(16)
        ->and($click->cohortMinimum)->toBe(5)
        ->and($click->bins)->toHaveCount(1);

    $bin = $click->bins[0];
    expect($bin->centerX)->toBe(248)
        ->and($bin->centerY)->toBe(248)
        ->and($bin->clicks)->toBe(5)
        ->and($bin->actors)->toBe(5)
        ->and($bin->rage)->toBe(5)
        ->and($bin->dead)->toBe(5);

    $element = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Element));
    expect($element->elements)->toHaveCount(1)
        ->and($element->elements[0]->key)->toBe('hero')
        ->and($element->elements[0]->x)->toBe(100)
        ->and($element->elements[0]->y)->toBe(200)
        ->and($element->elements[0]->width)->toBe(300)
        ->and($element->elements[0]->height)->toBe(100)
        ->and($element->elements[0]->clicks)->toBe(5)
        ->and($element->elements[0]->actors)->toBe(5)
        ->and($element->elements[0]->rage)->toBe(5)
        ->and($element->elements[0]->dead)->toBe(5)
        ->and($element->elements[0]->share)->toBe(55.56)
        ->and($element->elementTotal)->toBe(1);

    $rage = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Rage));
    expect($rage->status)->toBe(HeatmapResultStatus::Ready)
        ->and($rage->bins)->toHaveCount(1)
        ->and($rage->bins[0]->clicks)->toBe(5)
        ->and($rage->bins[0]->rage)->toBe(5);
});

it('suppresses the whole result when distinct consenting subjects are below the non-disableable minimum', function (): void {
    config()->set('signals.reporting.privacy.min_cohort_size', 1);
    $property = heatmapReadProperty('heatmap-read-suppressed');
    heatmapReadConfigure($property);
    heatmapReadSnapshot($property);
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 4; $i++) {
        $consent = heatmapReadConsent($property, 'small-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/', 'properties' => heatmapReadPoint(),
        ]);
    }

    $result = app(HeatmapRead::class)->query(new HeatmapQuery($now->toDateString(), $now->toDateString(), $property->id, '/', 'home-v1', HeatmapViewport::Desktop));

    expect($result->status)->toBe(HeatmapResultStatus::Suppressed)
        ->and($result->cohortMinimum)->toBe(5)
        ->and($result->bins)->toBe([])
        ->and($result->elements)->toBe([]);
});

it('deduplicates scroll reach per subject and view and suppresses small denominator, bands and complements', function (): void {
    $property = heatmapReadProperty('heatmap-read-scroll');
    heatmapReadConfigure($property, '/long');
    heatmapReadSnapshot($property, '/long', 'home-v1', [
        'image_height' => 3000,
        'document_height' => 3000,
        'element_bounds' => [],
    ]);
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 10; $i++) {
        $consent = heatmapReadConsent($property, 'scroll-' . $i);
        $viewId = (string) Str::uuid();
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.reach', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/long',
            'properties' => heatmapReadReach(1000, $viewId, 6000),
        ]);

        if ($i < 6) {
            SignalEvent::query()->create([
                'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
                'event_name' => 'custom.engagement.heatmap.reach', 'event_category' => 'engagement',
                'occurred_at' => $now, 'path' => '/long',
                'properties' => heatmapReadReach(2200, $viewId, 10000),
            ]);
        }
    }

    $result = app(HeatmapRead::class)->query(new HeatmapQuery($now->toDateString(), $now->toDateString(), $property->id, '/long', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Scroll));

    expect($result->status)->toBe(HeatmapResultStatus::Ready)
        ->and($result->scrollTotalViews)->toBe(10)
        ->and($result->scrollTotalActors)->toBe(10)
        ->and($result->bands)->toHaveCount(20);

    foreach ($result->bands as $index => $band) {
        if ($index < 12) {
            expect($band->suppressed)->toBeFalse()
                ->and($band->views)->toBe(10)
                ->and($band->actors)->toBe(10)
                ->and($band->reachPercent)->toBe(100.0);
        } else {
            expect($band->suppressed)->toBeTrue()
                ->and($band->views)->toBeNull()
                ->and($band->actors)->toBeNull()
                ->and($band->reachPercent)->toBeNull();
        }
    }
});

it('suppresses segment results when the complement cohort is below the minimum', function (): void {
    $property = heatmapReadProperty('heatmap-read-complement');
    heatmapReadConfigure($property, '/');
    heatmapReadSnapshot($property, '/');
    $now = CarbonImmutable::now();
    $consents = [];

    for ($i = 0; $i < 10; $i++) {
        $consents[$i] = heatmapReadConsent($property, 'complement-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consents[$i]->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/', 'properties' => heatmapReadPoint(),
        ]);

        if ($i < 6) {
            SignalEvent::query()->create([
                'tracked_property_id' => $property->id, 'consent_id' => $consents[$i]->id,
                'event_name' => 'page_view', 'event_category' => 'page_view',
                'occurred_at' => $now->subMinute(), 'path' => '/',
            ]);
        }
    }

    $partial = SignalSegment::query()->create([
        'name' => 'Partial complement', 'slug' => 'partial-complement', 'membership_type' => 'cohort',
        'match_type' => 'all', 'lookback_days' => 30, 'minimum_events' => 1,
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'page_view']],
    ]);
    for ($i = 0; $i < 10; $i++) {
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consents[$i]->id,
            'event_name' => 'cohort_full', 'event_category' => 'page_view',
            'occurred_at' => $now->subMinute(), 'path' => '/',
        ]);
    }
    $full = SignalSegment::query()->create([
        'name' => 'Full cohort', 'slug' => 'full-cohort', 'membership_type' => 'cohort',
        'match_type' => 'all', 'lookback_days' => 30, 'minimum_events' => 1,
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'cohort_full']],
    ]);

    $read = app(HeatmapRead::class);
    $date = $now->toDateString();
    $suppressed = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Click, $partial->id));
    $ready = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Click, $full->id));

    expect($suppressed->status)->toBe(HeatmapResultStatus::Suppressed)
        ->and($suppressed->bins)->toBe([])
        ->and($ready->status)->toBe(HeatmapResultStatus::Ready)
        ->and($ready->bins[0]->actors ?? null)->toBe(10);
});

it('suppresses element maps when the page cohort passes but approved elements are below the minimum', function (): void {
    $property = heatmapReadProperty('heatmap-read-element-suppressed');
    heatmapReadConfigure($property, '/');
    heatmapReadSnapshot($property, '/');
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 4; $i++) {
        $consent = heatmapReadConsent($property, 'element-small-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/',
            'properties' => heatmapReadPoint(['element_key' => 'hero', 'element_x_bp' => 5000, 'element_y_bp' => 5000]),
        ]);
    }
    $fifth = heatmapReadConsent($property, 'element-small-fifth');
    SignalEvent::query()->create([
        'tracked_property_id' => $property->id, 'consent_id' => $fifth->id,
        'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
        'occurred_at' => $now, 'path' => '/', 'properties' => heatmapReadPoint(),
    ]);

    $result = app(HeatmapRead::class)->query(new HeatmapQuery($now->toDateString(), $now->toDateString(), $property->id, '/', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Element));

    expect($result->status)->toBe(HeatmapResultStatus::Suppressed)
        ->and($result->elements)->toBe([]);
});

it('clamps edge click bins inside the snapshot and honors retention boundaries without a pruning watermark', function (): void {
    $property = heatmapReadProperty('heatmap-read-edge');
    heatmapReadConfigure($property, '/');
    heatmapReadSnapshot($property, '/');
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 5; $i++) {
        $consent = heatmapReadConsent($property, 'edge-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/',
            'properties' => heatmapReadPoint(['x_bp' => 10000, 'y_bp' => 5000]),
        ]);
    }

    $read = app(HeatmapRead::class);
    $result = $read->query(new HeatmapQuery($now->toDateString(), $now->toDateString(), $property->id, '/', 'home-v1', HeatmapViewport::Desktop));

    expect($result->bins[0]->x ?? null)->toBe(1424)
        ->and($result->bins[0]->centerX ?? null)->toBe(1432);

    config()->set('signals.retention.days.events', 7);
    $old = $now->subDays(10)->toDateString();

    expect($read->query(new HeatmapQuery($old, $old, $property->id, '/', 'home-v1', HeatmapViewport::Desktop))->status)
        ->toBe(HeatmapResultStatus::OutsideRetention);
});

it('supports cohort segments, approved wildcard paths and fail-closed statuses', function (): void {
    $property = heatmapReadProperty('heatmap-read-segments');
    heatmapReadConfigurePages($property, [
        ['path' => '/catalog/a', 'page_version' => 'home-v1'],
        ['path' => '/catalog/b', 'page_version' => 'home-v1'],
    ]);
    heatmapReadSnapshot($property, '/catalog/a');
    heatmapReadSnapshot($property, '/catalog/b');
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 10; $i++) {
        $consent = heatmapReadConsent($property, 'segment-' . $i);
        $path = $i < 5 ? '/catalog/a' : '/catalog/b';
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => $path, 'properties' => heatmapReadPoint(),
        ]);

        if ($i < 5) {
            SignalEvent::query()->create([
                'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
                'event_name' => 'page_view', 'event_category' => 'page_view',
                'occurred_at' => $now->subMinute(), 'path' => $path,
            ]);
        }
    }

    $segment = SignalSegment::query()->create([
        'name' => 'Catalog cohort', 'slug' => 'catalog-cohort', 'membership_type' => 'cohort',
        'match_type' => 'all', 'lookback_days' => 30, 'minimum_events' => 1,
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'page_view']],
    ]);
    $eventSegment = SignalSegment::query()->create([
        'name' => 'Event only', 'slug' => 'event-only', 'membership_type' => 'event',
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'page_view']],
    ]);
    $date = $now->toDateString();
    $read = app(HeatmapRead::class);

    $all = $read->query(new HeatmapQuery($date, $date, $property->id, '/catalog/a', 'home-v1', HeatmapViewport::Desktop));
    $cohort = $read->query(new HeatmapQuery($date, $date, $property->id, '/catalog/a', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Click, $segment->id));
    $wildcard = $read->query(new HeatmapQuery($date, $date, $property->id, '/catalog/*', 'home-v1', HeatmapViewport::Desktop));
    $unsupported = $read->query(new HeatmapQuery($date, $date, $property->id, '/catalog/a', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Click, $eventSegment->id));
    $mismatch = $read->query(new HeatmapQuery($date, $date, $property->id, '/catalog/a', 'old-v1', HeatmapViewport::Desktop));

    expect($all->bins[0]->clicks ?? null)->toBe(5)
        ->and($all->bins[0]->actors ?? null)->toBe(5)
        ->and($cohort->status)->toBe(HeatmapResultStatus::Ready)
        ->and($cohort->bins[0]->clicks ?? null)->toBe(5)
        ->and($wildcard->status)->toBe(HeatmapResultStatus::Ready)
        ->and($wildcard->bins[0]->clicks ?? null)->toBe(10)
        ->and($wildcard->bins[0]->actors ?? null)->toBe(10)
        ->and($wildcard->path)->toBe('/catalog/*')
        ->and($unsupported->status)->toBe(HeatmapResultStatus::UnsupportedSegment)
        ->and($mismatch->status)->toBe(HeatmapResultStatus::VersionMismatch)
        ->and(fn () => $read->query(new HeatmapQuery($date, $date, $property->id, '/other', 'home-v1', HeatmapViewport::Desktop)))
        ->toThrow(InvalidArgumentException::class);

    $options = $read->pages($property->id);
    expect($options)->toHaveCount(2)
        ->and($options[0]->path)->toBe('/catalog/a')
        ->and($options[0]->observed)->toBeTrue()
        ->and($options[1]->path)->toBe('/catalog/b')
        ->and($options[1]->observed)->toBeTrue();

    $property->forceFill(['raw_pruned_before' => CarbonImmutable::now()->addDay()])->save();
    $outside = $read->query(new HeatmapQuery($date, $date, $property->id, '/catalog/a', 'home-v1', HeatmapViewport::Desktop));
    expect($outside->status)->toBe(HeatmapResultStatus::OutsideRetention);
});

it('requires a live consent at query time and excludes scrubbed or anonymous observations', function (): void {
    $property = heatmapReadProperty('heatmap-read-live-consent');
    heatmapReadConfigure($property);
    heatmapReadSnapshot($property);
    $now = CarbonImmutable::now();
    $consents = [];

    for ($i = 0; $i < 6; $i++) {
        $consents[$i] = heatmapReadConsent($property, 'live-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consents[$i]->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/', 'properties' => heatmapReadPoint(),
        ]);
    }

    SignalEvent::query()->create([
        'tracked_property_id' => $property->id, 'consent_id' => null, 'consent_basis' => 'exempt',
        'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
        'occurred_at' => $now, 'path' => '/', 'properties' => heatmapReadPoint(),
    ]);
    SignalEvent::query()->create([
        'tracked_property_id' => $property->id, 'consent_id' => $consents[0]->id,
        'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
        'occurred_at' => $now, 'path' => '/', 'properties' => null,
    ]);

    $query = new HeatmapQuery($now->toDateString(), $now->toDateString(), $property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    $read = app(HeatmapRead::class);

    expect($read->query($query)->bins[0]->actors ?? null)->toBe(6);

    $consents[0]->update(['expires_at' => CarbonImmutable::now()->subSecond()]);
    expect($read->query($query)->bins[0]->actors ?? null)->toBe(5)
        ->and($read->query($query)->bins[0]->clicks ?? null)->toBe(5);

    $consents[1]->update(['expires_at' => CarbonImmutable::now()->subSecond()]);
    expect($read->query($query)->status)->toBe(HeatmapResultStatus::Suppressed);
});

it('falls back to document coordinates when the snapshot does not recognize the element key', function (): void {
    $property = heatmapReadProperty('heatmap-read-element-fallback');
    heatmapReadConfigure($property);
    heatmapReadSnapshot($property);
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 5; $i++) {
        $consent = heatmapReadConsent($property, 'fallback-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/',
            'properties' => heatmapReadPoint([
                'element_key' => 'unknown-element', 'element_x_bp' => 5000, 'element_y_bp' => 5000,
            ]),
        ]);
    }

    $result = app(HeatmapRead::class)->query(new HeatmapQuery($now->toDateString(), $now->toDateString(), $property->id, '/', 'home-v1', HeatmapViewport::Desktop));

    expect($result->bins)->toHaveCount(1)
        ->and($result->bins[0]->centerX)->toBe(728)
        ->and($result->bins[0]->centerY)->toBe(904);
});

it('excludes physically present rows before the effective retention start while keeping partial coverage', function (): void {
    config()->set('signals.retention.days.events', 7);
    $property = heatmapReadProperty('heatmap-read-retention-partial');
    heatmapReadConfigure($property);
    heatmapReadSnapshot($property);
    $now = CarbonImmutable::now();
    $from = $now->subDays(10)->toDateString();

    for ($i = 0; $i < 5; $i++) {
        $consent = heatmapReadConsent($property, 'retention-now-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/', 'properties' => heatmapReadPoint(),
        ]);
    }

    for ($i = 0; $i < 5; $i++) {
        $consent = heatmapReadConsent($property, 'retention-recent-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now->subDays(2), 'path' => '/',
            'properties' => heatmapReadPoint(['x_bp' => 2000]),
        ]);
    }

    for ($i = 0; $i < 5; $i++) {
        $consent = heatmapReadConsent($property, 'retention-expired-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now->subDays(10), 'path' => '/',
            'properties' => heatmapReadPoint(),
        ]);
    }

    $read = app(HeatmapRead::class);
    $query = new HeatmapQuery($from, $now->toDateString(), $property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    $result = $read->query($query);

    expect($result->status)->toBe(HeatmapResultStatus::Ready)
        ->and($result->partialCoverage)->toBeTrue()
        ->and($result->from)->toBe($from)
        ->and($result->bins)->toHaveCount(2);

    $clicks = array_map(static fn ($bin): int => $bin->clicks, $result->bins);
    sort($clicks);
    expect($clicks)->toBe([5, 5]);

    $property->forceFill(['raw_pruned_before' => $now->subDay()])->save();
    $watermarked = $read->query($query);

    expect($watermarked->partialCoverage)->toBeTrue()
        ->and($watermarked->bins)->toHaveCount(1)
        ->and($watermarked->bins[0]->clicks)->toBe(5);

    $expiredOnly = heatmapReadProperty('heatmap-read-retention-pages');
    heatmapReadConfigure($expiredOnly);

    for ($i = 0; $i < 5; $i++) {
        $consent = heatmapReadConsent($expiredOnly, 'retention-page-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $expiredOnly->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now->subDays(10), 'path' => '/', 'properties' => heatmapReadPoint(),
        ]);
    }

    $options = $read->pages($expiredOnly->id);
    expect($options)->toHaveCount(1)
        ->and($options[0]->observed)->toBeFalse();
});

it('normalizes numeric authored element keys across snapshot descriptors and aggregates', function (): void {
    $property = heatmapReadProperty('heatmap-read-numeric-key');
    heatmapReadConfigure($property);
    heatmapReadSnapshot($property, overrides: [
        'element_bounds' => ['123' => ['x' => 100, 'y' => 200, 'width' => 300, 'height' => 100]],
    ]);
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 5; $i++) {
        $consent = heatmapReadConsent($property, 'numeric-key-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/',
            'properties' => heatmapReadPoint([
                'element_key' => '123', 'element_x_bp' => 5000, 'element_y_bp' => 5000,
            ]),
        ]);
    }

    $read = app(HeatmapRead::class);
    $date = $now->toDateString();
    $click = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop));
    $element = $read->query(new HeatmapQuery($date, $date, $property->id, '/', 'home-v1', HeatmapViewport::Desktop, HeatmapType::Element));

    expect($click->bins)->toHaveCount(1)
        ->and($click->bins[0]->centerX)->toBe(248)
        ->and($click->bins[0]->centerY)->toBe(248)
        ->and($element->elements)->toHaveCount(1)
        ->and($element->elements[0]->key)->toBe('123')
        ->and($element->elements[0]->x)->toBe(100)
        ->and($element->elements[0]->y)->toBe(200);
});

it('records and queries consent-free spatial heatmaps when experience recording is exempt', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'anonymous',
        'marketing' => 'exempt',
        'identity_linkage' => 'exempt',
        'precise_location' => 'disabled',
        'experience_recording' => 'exempt',
    ]);
    $property = heatmapReadProperty('heatmap-read-consent-exempt');
    heatmapReadConfigure($property);
    heatmapReadSnapshot($property);
    $now = CarbonImmutable::now();
    $ingest = app(IngestSignalEvent::class);

    for ($i = 0; $i < 5; $i++) {
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/',
            'anonymous_id' => 'exempt-anon-' . $i,
            'session_identifier' => 'exempt-session-' . $i,
            'occurred_at' => $now->toIso8601String(),
        ], false);

        $spatial = $ingest->handle($property, [
            'event_name' => 'custom.engagement.heatmap.point',
            'event_category' => 'engagement',
            'path' => '/',
            'anonymous_id' => 'exempt-anon-' . $i,
            'session_identifier' => 'exempt-session-' . $i,
            'occurred_at' => $now->toIso8601String(),
            'properties' => heatmapReadPoint(['view_id' => (string) Str::uuid()]),
        ], false);

        expect($spatial->consent_id)->toBeNull()
            ->and($spatial->consent_basis)->toBe('exempt')
            ->and($spatial->signal_identity_id)->not->toBeNull()
            ->and($spatial->signal_session_id)->not->toBeNull();
    }

    expect(SignalIdentity::query()->count())->toBe(5)
        ->and(SignalSession::query()->count())->toBe(5);

    app()->instance('request', Request::create('/', 'GET', server: ['HTTP_SEC_GPC' => '1', 'HTTP_DNT' => '1']));

    $result = app(HeatmapRead::class)->query(new HeatmapQuery(
        $now->toDateString(),
        $now->toDateString(),
        $property->id,
        '/',
        'home-v1',
        HeatmapViewport::Desktop,
    ));

    expect($result->status)->toBe(HeatmapResultStatus::Ready)
        ->and($result->bins)->toHaveCount(1)
        ->and($result->bins[0]->actors)->toBe(5)
        ->and($result->bins[0]->clicks)->toBe(5);
});

it('aggregates consent-exempt scroll heatmaps with stable actor references', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'anonymous',
        'marketing' => 'exempt',
        'identity_linkage' => 'exempt',
        'precise_location' => 'disabled',
        'experience_recording' => 'exempt',
    ]);
    $property = heatmapReadProperty('heatmap-read-scroll-exempt');
    heatmapReadConfigure($property, '/long');
    heatmapReadSnapshot($property, '/long', 'home-v1', [
        'image_height' => 3000,
        'document_height' => 3000,
        'element_bounds' => [],
    ]);
    $now = CarbonImmutable::now();
    $ingest = app(IngestSignalEvent::class);

    for ($i = 0; $i < 5; $i++) {
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/long',
            'anonymous_id' => 'scroll-exempt-anon-' . $i,
            'session_identifier' => 'scroll-exempt-session-' . $i,
            'occurred_at' => $now->toIso8601String(),
        ], false);

        $reach = $ingest->handle($property, [
            'event_name' => 'custom.engagement.heatmap.reach',
            'event_category' => 'engagement',
            'path' => '/long',
            'anonymous_id' => 'scroll-exempt-anon-' . $i,
            'session_identifier' => 'scroll-exempt-session-' . $i,
            'occurred_at' => $now->toIso8601String(),
            'properties' => heatmapReadReach(2200, (string) Str::uuid(), 10000),
        ], false);

        expect($reach->consent_basis)->toBe('exempt')
            ->and($reach->signal_identity_id)->not->toBeNull()
            ->and($reach->signal_session_id)->not->toBeNull();
    }

    $result = app(HeatmapRead::class)->query(new HeatmapQuery(
        $now->toDateString(),
        $now->toDateString(),
        $property->id,
        '/long',
        'home-v1',
        HeatmapViewport::Desktop,
        HeatmapType::Scroll,
    ));

    expect($result->status)->toBe(HeatmapResultStatus::Ready)
        ->and($result->scrollTotalViews)->toBe(5)
        ->and($result->scrollTotalActors)->toBe(5)
        ->and($result->bands)->toHaveCount(20)
        ->and($result->bands[0]->views)->toBe(5)
        ->and($result->bands[19]->views)->toBe(5);
});

it('excludes heatmap observations without a stable actor from cohort counts', function (): void {
    $property = heatmapReadProperty('heatmap-read-unstable-actors');
    heatmapReadConfigure($property);
    $now = CarbonImmutable::now();

    for ($i = 0; $i < 5; $i++) {
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => null, 'consent_basis' => 'exempt',
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/', 'properties' => heatmapReadPoint(),
        ]);
    }

    $read = app(HeatmapRead::class);
    $query = new HeatmapQuery($now->toDateString(), $now->toDateString(), $property->id, '/', 'home-v1', HeatmapViewport::Desktop);

    expect($read->query($query)->status)->toBe(HeatmapResultStatus::NoData);

    for ($i = 0; $i < 4; $i++) {
        $consent = heatmapReadConsent($property, 'stable-' . $i);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => '/', 'properties' => heatmapReadPoint(),
        ]);
    }

    expect($read->query($query)->status)->toBe(HeatmapResultStatus::Suppressed);
});
