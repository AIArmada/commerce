<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Extensions\PageViewReportService;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

uses(SignalsTestCase::class);

it('returns aggregated page views for the current owner only', function (): void {
    /** @var User $ownerA */
    $ownerA = User::query()->create([
        'name' => 'Report Owner A',
        'email' => 'report-owner-a@signals.test',
        'password' => 'secret',
    ]);

    /** @var User $ownerB */
    $ownerB = User::query()->create([
        'name' => 'Report Owner B',
        'email' => 'report-owner-b@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $propertyA = TrackedProperty::query()->create([
        'name' => 'Owner A Property',
        'slug' => 'owner-a-property-report',
        'write_key' => 'owner-a-property-report-key',
    ]);
    $propertyA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $propertyB = TrackedProperty::query()->create([
        'name' => 'Owner B Property',
        'slug' => 'owner-b-property-report',
        'write_key' => 'owner-b-property-report-key',
    ]);
    $propertyB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $sessionA1 = SignalSession::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'session_identifier' => 'report-session-a-1',
        'started_at' => CarbonImmutable::parse('2026-01-01 10:00:00'),
    ]);
    $sessionA1->assignOwner($ownerA)->save();

    $sessionA2 = SignalSession::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'session_identifier' => 'report-session-a-2',
        'started_at' => CarbonImmutable::parse('2026-01-01 11:00:00'),
    ]);
    $sessionA2->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $sessionB = SignalSession::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'session_identifier' => 'report-session-b-1',
        'started_at' => CarbonImmutable::parse('2026-01-01 12:00:00'),
    ]);
    $sessionB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $eventA1 = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_session_id' => $sessionA1->id,
        'occurred_at' => CarbonImmutable::parse('2026-01-01 10:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/pricing',
        'url' => 'https://owner-a.test/pricing',
    ]);
    $eventA1->assignOwner($ownerA)->save();

    $eventA2 = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_session_id' => $sessionA2->id,
        'occurred_at' => CarbonImmutable::parse('2026-01-01 11:15:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/pricing',
        'url' => 'https://owner-a.test/pricing',
    ]);
    $eventA2->assignOwner($ownerA)->save();

    $customEvent = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_session_id' => $sessionA2->id,
        'occurred_at' => CarbonImmutable::parse('2026-01-01 11:30:00'),
        'event_name' => 'purchase_completed',
        'event_category' => 'conversion',
        'path' => '/pricing',
        'url' => 'https://owner-a.test/pricing',
    ]);
    $customEvent->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $eventB = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'signal_session_id' => $sessionB->id,
        'occurred_at' => CarbonImmutable::parse('2026-01-01 12:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/pricing',
        'url' => 'https://owner-b.test/pricing',
    ]);
    $eventB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $result = SignalEvent::pageViewRows()
        ->first();

    expect($result)->not()->toBeNull()
        ->and($result?->tracked_property_id)->toBe($propertyA->id)
        ->and($result?->page_path)->toBe('/pricing')
        ->and((int) ($result?->views ?? 0))->toBe(2)
        ->and((int) ($result?->visitors ?? 0))->toBe(2)
        ->and($result?->trackedProperty?->name)->toBe('Owner A Property')
        ->and(app(TelemetryRead::class)->propertyOptions())
        ->toBe([$propertyA->id => 'Owner A Property']);
});

it('bounds the page view table to the requested day range', function (): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Bounded Page View Property',
        'slug' => 'bounded-page-view-property',
        'write_key' => 'bounded-page-view-key',
    ]);

    foreach (['2026-01-01 10:00:00', '2026-01-02 10:00:00'] as $occurredAt) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'occurred_at' => CarbonImmutable::parse($occurredAt),
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/pricing',
            'url' => 'https://bounded.test/pricing',
        ]);
    }

    $row = SignalEvent::pageViewRows(from: CarbonImmutable::parse('2026-01-01'), until: CarbonImmutable::parse('2026-01-01'))
        ->first();

    expect($row)->not->toBeNull()
        ->and((int) $row?->views)->toBe(1)
        ->and($row?->last_seen_at)->toContain('2026-01-01');
});

it('groups missing paths and explicit root paths together and counts anonymous visitors', function (): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Root Page Property',
        'slug' => 'root-page-property',
        'write_key' => 'root-page-key',
    ]);

    foreach ([null, '/'] as $path) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'occurred_at' => CarbonImmutable::now(),
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => $path,
        ]);
    }

    $rows = SignalEvent::pageViewRows(trackedPropertyId: $property->id)->get();
    $summary = app(DashboardRead::class)->report('page_view', trackedPropertyId: $property->id);

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->page_path)->toBe('/')
        ->and((int) $rows->first()->views)->toBe(2)
        ->and($summary['total_visitors'])->toBe(2);
});

it('computes the page view summary in one aggregate query', function (): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Aggregate Page Property',
        'slug' => 'aggregate-page-property',
        'write_key' => 'aggregate-page-key',
    ]);

    foreach ([null, '/'] as $path) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'occurred_at' => CarbonImmutable::now(),
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => $path,
        ]);
    }

    DB::enableQueryLog();
    DB::flushQueryLog();

    $summary = app(PageViewReportService::class)->summary($property->id);

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($summary)->toBe([
            'total_page_views' => 2,
            'total_visitors' => 2,
            'total_pages' => 1,
        ]);
});

it('distinguishes visitor identifier kinds and property-local page paths', function (): void {
    $first = TrackedProperty::query()->create(['name' => 'First Site', 'slug' => 'first-site', 'write_key' => 'first-site']);
    $second = TrackedProperty::query()->create(['name' => 'Second Site', 'slug' => 'second-site', 'write_key' => 'second-site']);
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $first->id, 'external_id' => 'same-id']);
    $session = new SignalSession([
        'tracked_property_id' => $first->id,
        'consent_basis' => 'anonymous',
        'started_at' => CarbonImmutable::parse('2026-03-10 10:00:00'),
    ]);
    $session->forceFill(['id' => $identity->id])->save();

    foreach ([
        ['tracked_property_id' => $first->id, 'signal_identity_id' => $identity->id],
        ['tracked_property_id' => $first->id, 'signal_identity_id' => $identity->id],
        ['tracked_property_id' => $first->id, 'signal_session_id' => $session->id],
        ['tracked_property_id' => $second->id],
    ] as $attributes) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            ...$attributes,
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/',
            'occurred_at' => CarbonImmutable::parse('2026-03-10 10:00:00'),
        ]);
    }

    expect(app(PageViewReportService::class)->summary(from: '2026-03-10', until: '2026-03-10'))->toBe([
        'total_page_views' => 4,
        'total_visitors' => 3,
        'total_pages' => 2,
    ]);
});

it('uses the same fail-closed segment scope in page rows and summaries', function (): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Segment scoped pages',
        'slug' => 'segment-scoped-pages',
        'write_key' => 'segment-scoped-pages',
    ]);
    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'occurred_at' => CarbonImmutable::now(),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/',
    ]);

    $missingSegment = '00000000-0000-7000-8000-000000000001';
    $service = app(PageViewReportService::class);

    expect($service->getTableQuery($missingSegment, $property->id)->get())->toBeEmpty()
        ->and($service->summary($property->id, signalSegmentId: $missingSegment))->toBe([
            'total_page_views' => 0,
            'total_visitors' => 0,
            'total_pages' => 0,
        ]);
});
