<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Ingestion\Extensions\ConversionFunnelReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\LiveActivityReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\PageViewReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\RetentionReportService;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

uses(SignalsTestCase::class);

function createBoundedReportProperty(string $suffix, string $timezone = 'UTC'): TrackedProperty
{
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Bounded Report Owner ' . $suffix,
        'email' => 'bounded-report-' . $suffix . '@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    return TrackedProperty::query()->create([
        'name' => 'Bounded Report Property ' . $suffix,
        'slug' => 'bounded-report-' . $suffix,
        'write_key' => 'bounded-report-' . $suffix,
        'timezone' => $timezone,
    ]);
}

function createBoundedFunnelJourney(TrackedProperty $property, SignalIdentity $identity, string $occurredAt): void
{
    $steps = [
        ['page_view', 'page_view', 0],
        ['page_view', 'page_view', 5],
        ['conversion.completed', 'conversion', 10],
    ];

    foreach ($steps as [$eventName, $category, $offsetMinutes]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $identity->id,
            'occurred_at' => CarbonImmutable::parse($occurredAt)->addMinutes($offsetMinutes),
            'event_name' => $eventName,
            'event_category' => $category,
            'revenue_minor' => $category === 'conversion' ? 5000 : 0,
        ]);
    }
}

it('applies a default window to unbounded funnel reports', function (): void {
    $property = createBoundedReportProperty('funnel-window');

    $recentIdentity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'recent-funnel-visitor',
    ]);
    createBoundedFunnelJourney($property, $recentIdentity, CarbonImmutable::now()->subDay()->toDateTimeString());

    $staleIdentity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'stale-funnel-visitor',
    ]);
    createBoundedFunnelJourney($property, $staleIdentity, CarbonImmutable::now()->subDays(120)->toDateTimeString());

    $summary = app(ConversionFunnelReportService::class)->summary($property->id);

    expect($summary['started'])->toBe(1)
        ->and($summary['paid'])->toBe(1)
        ->and($summary['revenue_minor'])->toBe(5000);
});

it('includes the final event in a complete funnel report', function (): void {
    $property = createBoundedReportProperty('funnel-complete');

    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'complete-funnel-visitor',
    ]);
    createBoundedFunnelJourney($property, $identity, '2026-03-10 10:00:00');

    $stages = app(ConversionFunnelReportService::class)->stages($property->id, '2026-03-10', '2026-03-10');

    expect($stages[0]['count'])->toBe(1)
        ->and($stages[1]['count'])->toBe(1)
        ->and($stages[2]['count'])->toBe(1);
});

it('applies a default window to unbounded retention reports', function (): void {
    $property = createBoundedReportProperty('retention-window');

    SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'recent-retained-visitor',
        'first_seen_at' => CarbonImmutable::now()->subDay(),
        'last_seen_at' => CarbonImmutable::now(),
    ]);

    SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'stale-retained-visitor',
        'first_seen_at' => CarbonImmutable::now()->subDays(120),
        'last_seen_at' => CarbonImmutable::now()->subDays(119),
    ]);

    $summary = app(RetentionReportService::class)->summary($property->id);

    expect($summary['cohorts'])->toBe(1)
        ->and($summary['identities'])->toBe(1);
});

it('includes all matching identities in retention reports', function (): void {
    $property = createBoundedReportProperty('retention-complete');

    SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'complete-visitor-one',
        'first_seen_at' => CarbonImmutable::parse('2026-01-05 10:00:00'),
        'last_seen_at' => CarbonImmutable::parse('2026-01-06 10:00:00'),
    ]);

    SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'complete-visitor-two',
        'first_seen_at' => CarbonImmutable::parse('2026-01-06 10:00:00'),
        'last_seen_at' => CarbonImmutable::parse('2026-01-07 10:00:00'),
    ]);

    $summary = app(RetentionReportService::class)->summary($property->id, '2026-01-01', '2026-01-31');

    expect($summary['cohorts'])->toBe(2)
        ->and($summary['identities'])->toBe(2);
});

it('counts funnel progress after more than twenty-five thousand matching events', function (): void {
    $property = createBoundedReportProperty('funnel-scale');
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'scale-funnel-visitor',
    ]);

    DB::insert(
        "INSERT INTO signal_events (id, tracked_property_id, consent_basis, signal_identity_id, owner_type, owner_id, occurred_at, event_name, event_category, revenue_minor, currency)
         SELECT uuidv7(), ?::uuid, 'anonymous', ?::uuid, ?, ?::uuid, TIMESTAMPTZ '2026-03-10 09:00:00+00' + n * INTERVAL '1 millisecond', 'page_view', 'page_view', 0, ?
         FROM generate_series(1, 25001) AS series(n)",
        [$property->id, $identity->id, $property->owner_type, $property->owner_id, $property->currency],
    );

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:00:00+00'),
        'event_name' => 'conversion.completed',
        'event_category' => 'conversion',
        'revenue_minor' => 5000,
    ]);

    $summary = app(ConversionFunnelReportService::class)->summary($property->id, '2026-03-10', '2026-03-10');

    expect($summary['started'])->toBe(1)
        ->and($summary['completed'])->toBe(1)
        ->and($summary['paid'])->toBe(1)
        ->and($summary['revenue_minor'])->toBe(5000);
});

it('counts every cohort member beyond twenty-five thousand identities', function (): void {
    $property = createBoundedReportProperty('retention-scale');

    DB::insert(
        "INSERT INTO signal_identities (id, tracked_property_id, consent_basis, owner_type, owner_id, external_id, first_seen_at, last_seen_at)
         SELECT uuidv7(), ?::uuid, 'anonymous', ?, ?::uuid, 'scale-visitor-' || n, TIMESTAMPTZ '2026-01-01 10:00:00+00', TIMESTAMPTZ '2026-01-10 10:00:00+00'
         FROM generate_series(1, 25001) AS series(n)",
        [$property->id, $property->owner_type, $property->owner_id],
    );

    DB::insert(
        "INSERT INTO signal_events (id, tracked_property_id, consent_basis, signal_identity_id, owner_type, owner_id, occurred_at, event_name, event_category, revenue_minor, currency)
         SELECT uuidv7(), tracked_property_id, 'anonymous', id, owner_type, owner_id, TIMESTAMPTZ '2026-01-10 10:00:00+00', 'page_view', 'page_view', 0, ?
         FROM signal_identities WHERE tracked_property_id = ?::uuid",
        [$property->currency, $property->id],
    );

    $summary = app(RetentionReportService::class)->summary($property->id, '2026-01-01', '2026-01-31');

    expect($summary['cohorts'])->toBe(1)
        ->and($summary['identities'])->toBe(25001)
        ->and($summary['windows'][0]['eligible'])->toBe(25001)
        ->and($summary['windows'][0]['retained'])->toBe(25001)
        ->and($summary['windows'][0]['retention_rate'])->toBe(100.0);
});

it('uses property-local half-open day ranges across raw reports and daily telemetry including daylight saving', function (): void {
    $newYork = createBoundedReportProperty('new-york-date', 'America/New_York');
    $kualaLumpur = TrackedProperty::query()->create([
        'name' => 'Kuala Lumpur date',
        'slug' => 'kuala-lumpur-date',
        'write_key' => 'kuala-lumpur-date-key',
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    foreach ([$newYork, $kualaLumpur] as $property) {
        foreach (['2026-03-08 04:59:59+00', '2026-03-08 05:00:00+00', '2026-03-09 03:59:59+00', '2026-03-09 04:00:00+00'] as $time) {
            SignalEvent::query()->create(['consent_basis' => 'anonymous',
                'tracked_property_id' => $property->id,
                'occurred_at' => CarbonImmutable::parse($time),
                'event_name' => 'page_view',
                'event_category' => 'page_view',
            ]);
        }
    }

    $pageViews = app(PageViewReportService::class);
    $live = app(LiveActivityReportService::class);
    $daily = app(DailyTelemetryRead::class);

    expect($pageViews->summary($newYork->id, '2026-03-08', '2026-03-08')['total_page_views'])->toBe(2)
        ->and($pageViews->summary($kualaLumpur->id, '2026-03-08', '2026-03-08')['total_page_views'])->toBe(2)
        ->and($pageViews->summary(null, '2026-03-08', '2026-03-08')['total_page_views'])->toBe(4)
        ->and($live->summary($newYork->id, '2026-03-08', '2026-03-08')['events'])->toBe(2)
        ->and($daily->forProperty(CarbonImmutable::parse('2026-03-08'), $newYork->id)->pageViews)->toBe(2)
        ->and($daily->forProperty(CarbonImmutable::parse('2026-03-08'), $kualaLumpur->id)->pageViews)->toBe(2);
});

it('solves overlapping unordered steps beyond twenty-five thousand events without enumerating assignments', function (): void {
    $property = createBoundedReportProperty('unordered-scale');
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'unordered-scale-visitor',
    ]);

    DB::insert(
        "INSERT INTO signal_events (id, tracked_property_id, consent_basis, signal_identity_id, owner_type, owner_id, occurred_at, event_name, event_category, revenue_minor, currency)
         SELECT uuidv7(), ?::uuid, 'anonymous', ?::uuid, ?, ?::uuid, TIMESTAMPTZ '2026-03-10 09:00:00+00' + n * INTERVAL '1 second', 'page_view', 'page_view', n, ?
         FROM generate_series(1, 25001) AS series(n)",
        [$property->id, $identity->id, $property->owner_type, $property->owner_id, $property->currency],
    );

    $saved = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Overlapping unordered scale',
        'slug' => 'unordered-scale',
        'report_type' => 'conversion_funnel',
        'settings' => [
            'funnel_order' => 'unordered',
            'conversion_window_minutes' => 1,
            'funnel_steps' => [
                ['label' => 'One', 'event_name' => 'page_view'],
                ['label' => 'Two', 'event_name' => 'page_view'],
                ['label' => 'Three', 'event_name' => 'page_view'],
            ],
        ],
    ]);

    $stages = app(ConversionFunnelReportService::class)->stages($property->id, '2026-03-10', '2026-03-10', savedReportId: $saved->id);

    expect(array_column($stages, 'count'))->toBe([1, 1, 1])
        ->and($stages[2]['average_duration_seconds'])->toBe(2.0)
        ->and($stages[2]['revenue_minor'])->toBe(1);
});
