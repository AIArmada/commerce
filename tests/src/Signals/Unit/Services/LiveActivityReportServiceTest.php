<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Extensions\LiveActivityReportService;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('builds an owner-safe live activity report', function (): void {
    /** @var User $ownerA */
    $ownerA = User::query()->create([
        'name' => 'Live Owner A',
        'email' => 'live-owner-a@signals.test',
        'password' => 'secret',
    ]);

    /** @var User $ownerB */
    $ownerB = User::query()->create([
        'name' => 'Live Owner B',
        'email' => 'live-owner-b@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $propertyA = TrackedProperty::query()->create([
        'name' => 'Owner A Live Property',
        'slug' => 'owner-a-live-property',
        'write_key' => 'owner-a-live-key',
    ]);
    $propertyA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $propertyB = TrackedProperty::query()->create([
        'name' => 'Owner B Live Property',
        'slug' => 'owner-b-live-property',
        'write_key' => 'owner-b-live-key',
    ]);
    $propertyB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $pageViewA = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/home',
    ]);
    $pageViewA->assignOwner($ownerA)->save();

    $conversionA = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:10:00'),
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'path' => '/checkout',
        'revenue_minor' => 25000,
    ]);
    $conversionA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $pageViewB = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/other',
    ]);
    $pageViewB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $service = app(LiveActivityReportService::class);
    $summary = $service->summary($propertyA->id, '2026-03-10', '2026-03-10');
    $firstRow = $service->getTableQuery($propertyA->id, '2026-03-10', '2026-03-10')->first();

    expect($summary['events'])->toBe(2)
        ->and($summary['page_views'])->toBe(1)
        ->and($summary['conversions'])->toBe(1)
        ->and($summary['revenue_minor'])->toBe(25000)
        ->and($firstRow)->not()->toBeNull()
        ->and($firstRow?->tracked_property_id)->toBe($propertyA->id)
        ->and($firstRow?->event_name)->toBe('order.paid')
        ->and(app(TelemetryRead::class)->propertyOptions())
        ->toBe([$propertyA->id => 'Owner A Live Property']);
});

it('limits live activity table hydration to report-safe attributes', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Private activity', 'slug' => 'private-activity']);
    app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'custom.private', 'anonymous_id' => 'private-anonymous', 'external_id' => 'private-account',
        'email' => 'private@example.test', 'session_identifier' => 'private-session',
        'properties' => ['private_value' => 'secret'], 'occurred_at' => '2026-10-01T10:00:00Z',
    ], true);

    $row = SignalEvent::liveActivityRows($property->id)->sole();
    expect($row->relationLoaded('identity'))->toBeFalse()
        ->and($row->getAttributes())->not->toHaveKeys(['properties', 'signal_identity_id', 'consent_id'])
        ->and($row->session?->getAttributes())->not->toHaveKeys(['ip_address', 'latitude', 'longitude', 'resolved_city', 'session_identifier'])
        ->and($row->trackedProperty?->getAttributes())->not->toHaveKey('write_key')
        ->and($row->trackedProperty?->name)->toBe('Private activity');

    config()->set('signals.features.monetary.enabled', false);
    expect(SignalEvent::liveActivityRows($property->id)->sole()->getAttributes())->not->toHaveKeys(['revenue_minor', 'currency']);
});

it('computes owner-safe live visitors grouped by current page and entry flow', function (): void {
    CarbonImmutable::setTestNow('2026-12-26 15:00:00');

    try {
        $ownerA = User::query()->create(['name' => 'RT Owner A', 'email' => 'rt-a@signals.test', 'password' => 'secret']);
        $ownerB = User::query()->create(['name' => 'RT Owner B', 'email' => 'rt-b@signals.test', 'password' => 'secret']);

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));
        $propertyA = TrackedProperty::query()->create(['name' => 'RT A', 'slug' => 'rt-a']);
        $propertyA->assignOwner($ownerA)->save();

        $session1 = SignalSession::query()->create([
            'tracked_property_id' => $propertyA->id,
            'consent_basis' => 'anonymous',
            'started_at' => CarbonImmutable::now()->subMinutes(4),
            'ended_at' => CarbonImmutable::now()->subMinute(),
            'duration_milliseconds' => 180000,
            'active_duration_milliseconds' => 90000,
            'entry_path' => '/',
            'exit_path' => '/checkout',
        ]);
        $session1->assignOwner($ownerA)->save();

        $session2 = SignalSession::query()->create([
            'tracked_property_id' => $propertyA->id,
            'consent_basis' => 'anonymous',
            'started_at' => CarbonImmutable::now()->subMinutes(3),
            'ended_at' => CarbonImmutable::now()->subSeconds(30),
            'duration_milliseconds' => 120000,
            'active_duration_milliseconds' => 60000,
            'entry_path' => '/pricing',
            'exit_path' => '/checkout',
        ]);
        $session2->assignOwner($ownerA)->save();

        $events = [
            ['signal_session_id' => $session1->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'path' => '/', 'occurred_at' => CarbonImmutable::now()->subMinutes(4)],
            ['signal_session_id' => $session1->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'path' => '/checkout', 'occurred_at' => CarbonImmutable::now()->subMinutes(2)],
            ['signal_session_id' => $session1->id, 'event_name' => 'custom.heartbeat', 'event_category' => 'custom', 'path' => null, 'occurred_at' => CarbonImmutable::now()->subMinute()],
            ['signal_session_id' => $session2->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'path' => '/checkout', 'occurred_at' => CarbonImmutable::now()->subSeconds(30)],
            ['signal_session_id' => $session2->id, 'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'custom', 'path' => '/ignored', 'occurred_at' => CarbonImmutable::now()->subSeconds(10)],
            ['signal_session_id' => $session1->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'path' => '/stale', 'occurred_at' => CarbonImmutable::now()->subMinutes(20)],
        ];

        foreach ($events as $event) {
            SignalEvent::query()->create([
                'consent_basis' => 'anonymous',
                'tracked_property_id' => $propertyA->id,
                ...$event,
            ])->assignOwner($ownerA)->save();
        }

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));
        $propertyB = TrackedProperty::query()->create(['name' => 'RT B', 'slug' => 'rt-b']);
        $propertyB->assignOwner($ownerB)->save();
        SignalEvent::query()->create([
            'consent_basis' => 'anonymous',
            'tracked_property_id' => $propertyB->id,
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/other-owner',
            'occurred_at' => CarbonImmutable::now()->subSeconds(20),
        ])->assignOwner($ownerB)->save();

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));
        config()->set('signals.reporting.privacy.suppression_scope', 'sensitive');

        $live = app(LiveActivityReportService::class)->liveVisitors($propertyA->id, 5);

        expect($live['window_minutes'])->toBe(5)
            ->and($live['active_visitors'])->toBe(2)
            ->and($live['active_sessions'])->toBe(2)
            ->and($live['active_pages'])->toBe(1)
            ->and($live['events'])->toBe(4)
            ->and($live['page_views'])->toBe(3)
            ->and($live['avg_duration_milliseconds'])->toBe(150000)
            ->and($live['avg_active_duration_milliseconds'])->toBe(75000)
            ->and($live['suppressed'])->toBeFalse()
            ->and($live['pages'])->toHaveCount(1)
            ->and($live['pages'][0]['path'])->toBe('/checkout')
            ->and($live['pages'][0]['visitors'])->toBe(2)
            ->and($live['pages'][0]['sessions'])->toBe(2)
            ->and($live['flows'])->toBe([
                [
                    'tracked_property_id' => $propertyA->id,
                    'entry_path' => '/',
                    'current_path' => '/checkout',
                    'visitors' => 1,
                    'avg_duration_milliseconds' => 180000,
                    'avg_active_duration_milliseconds' => 90000,
                ],
                [
                    'tracked_property_id' => $propertyA->id,
                    'entry_path' => '/pricing',
                    'current_path' => '/checkout',
                    'visitors' => 1,
                    'avg_duration_milliseconds' => 120000,
                    'avg_active_duration_milliseconds' => 60000,
                ],
            ]);

        config()->set('signals.reporting.privacy.min_cohort_size', 5);
        config()->set('signals.reporting.privacy.suppression_scope', 'all_breakdowns');

        $suppressed = app(LiveActivityReportService::class)->liveVisitors($propertyA->id, 5);

        expect($suppressed['active_visitors'])->toBe(2)
            ->and($suppressed['pages'])->toBe([])
            ->and($suppressed['flows'])->toBe([])
            ->and($suppressed['suppressed'])->toBeTrue();
    } finally {
        CarbonImmutable::setTestNow();
    }
});
