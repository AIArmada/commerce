<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Extensions\RetentionReportService;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('builds an owner-safe retention cohort report', function (): void {
    /** @var User $ownerA */
    $ownerA = User::query()->create([
        'name' => 'Retention Owner A',
        'email' => 'retention-owner-a@signals.test',
        'password' => 'secret',
    ]);

    /** @var User $ownerB */
    $ownerB = User::query()->create([
        'name' => 'Retention Owner B',
        'email' => 'retention-owner-b@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $propertyA = TrackedProperty::query()->create([
        'name' => 'Owner A Retention Property',
        'slug' => 'owner-a-retention-property',
        'write_key' => 'owner-a-retention-key',
    ]);
    $propertyA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $propertyB = TrackedProperty::query()->create([
        'name' => 'Owner B Retention Property',
        'slug' => 'owner-b-retention-property',
        'write_key' => 'owner-b-retention-key',
    ]);
    $propertyB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $identityA1 = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'external_id' => 'retention-a-1',
        'first_seen_at' => CarbonImmutable::parse('2026-01-01 10:00:00'),
        'last_seen_at' => CarbonImmutable::parse('2026-02-10 10:00:00'),
    ]);
    $identityA1->assignOwner($ownerA)->save();

    $identityA2 = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'external_id' => 'retention-a-2',
        'first_seen_at' => CarbonImmutable::parse('2026-01-01 12:00:00'),
        'last_seen_at' => CarbonImmutable::parse('2026-01-05 12:00:00'),
    ]);
    $identityA2->assignOwner($ownerA)->save();

    $identityA3 = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'external_id' => 'retention-a-3',
        'first_seen_at' => CarbonImmutable::parse('2026-01-10 09:00:00'),
        'last_seen_at' => CarbonImmutable::parse('2026-02-20 09:00:00'),
    ]);
    $identityA3->assignOwner($ownerA)->save();

    foreach ([
        [$identityA1, '2026-01-31 10:00:00'],
        [$identityA2, '2026-01-05 12:00:00'],
        [$identityA3, '2026-01-20 09:00:00'],
        [$identityA3, '2026-02-20 09:00:00'],
    ] as [$identity, $date]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $propertyA->id,
            'signal_identity_id' => $identity->id,
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'occurred_at' => CarbonImmutable::parse($date),
        ]);
    }

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $identityB = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'external_id' => 'retention-b-1',
        'first_seen_at' => CarbonImmutable::parse('2026-01-01 08:00:00'),
        'last_seen_at' => CarbonImmutable::parse('2026-03-01 08:00:00'),
    ]);
    $identityB->assignOwner($ownerB)->save();

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'signal_identity_id' => $identityB->id,
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'occurred_at' => CarbonImmutable::parse('2026-01-31 10:00:00'),
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $service = app(RetentionReportService::class);
    $summary = $service->summary($propertyA->id, '2026-01-01', '2026-01-31');
    $rows = $service->rows($propertyA->id, '2026-01-01', '2026-01-31');

    expect($service->report($propertyA->id, '2026-01-01', '2026-01-31'))
        ->toBe(['summary' => $summary, 'rows' => $rows]);

    expect($summary['cohorts'])->toBe(2)
        ->and($summary['identities'])->toBe(3)
        ->and($summary['windows'])->toBe([
            ['days' => 7, 'eligible' => 3, 'retained' => 2, 'retention_rate' => 66.67],
            ['days' => 30, 'eligible' => 2, 'retained' => 1, 'retention_rate' => 50.0],
        ])
        ->and($rows)->toHaveCount(2)
        ->and($rows[0]['cohort_date'])->toBe('2026-01-10')
        ->and($rows[0]['cohort_size'])->toBe(1)
        ->and($rows[0]['windows'])->toBe([
            ['days' => 7, 'eligible' => 1, 'retained' => 1, 'retention_rate' => 100.0],
            ['days' => 30, 'eligible' => 0, 'retained' => 0, 'retention_rate' => null],
        ])
        ->and($rows[1]['cohort_date'])->toBe('2026-01-01')
        ->and($rows[1]['cohort_size'])->toBe(2)
        ->and($rows[1]['windows'])->toBe([
            ['days' => 7, 'eligible' => 2, 'retained' => 1, 'retention_rate' => 50.0],
            ['days' => 30, 'eligible' => 2, 'retained' => 1, 'retention_rate' => 50.0],
        ])
        ->and(app(TelemetryRead::class)->propertyOptions())
        ->toBe([$propertyA->id => 'Owner A Retention Property']);
});

it('uses saved retention windows from saved reports', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Retention Windows Owner',
        'email' => 'retention-windows-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Retention Windows Property',
        'slug' => 'retention-windows-property',
        'write_key' => 'retention-windows-key',
    ]);

    $identityOne = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'retention-window-identity-1',
        'first_seen_at' => CarbonImmutable::parse('2026-01-01 10:00:00'),
        'last_seen_at' => CarbonImmutable::parse('2026-01-20 10:00:00'),
    ]);

    $identityTwo = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'retention-window-identity-2',
        'first_seen_at' => CarbonImmutable::parse('2026-01-01 12:00:00'),
        'last_seen_at' => CarbonImmutable::parse('2026-01-02 12:00:00'),
    ]);

    foreach ([
        [$identityOne, '2026-01-20 10:00:00'],
        [$identityTwo, '2026-01-02 12:00:00'],
    ] as [$identity, $date]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $identity->id,
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'occurred_at' => CarbonImmutable::parse($date),
        ]);
    }

    $savedReport = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Retention 1d and 14d',
        'slug' => 'retention-1d-14d',
        'report_type' => 'retention',
        'settings' => [
            'retention_windows' => [
                ['days' => 1],
                ['days' => 14],
            ],
        ],
    ]);

    $service = app(RetentionReportService::class);
    $summary = $service->summary(null, '2026-01-01', '2026-01-31', null, $savedReport->id);
    $rows = $service->rows(null, '2026-01-01', '2026-01-31', null, $savedReport->id);

    expect($summary['windows'])->toBe([
        ['days' => 1, 'eligible' => 2, 'retained' => 2, 'retention_rate' => 100.0],
        ['days' => 14, 'eligible' => 2, 'retained' => 1, 'retention_rate' => 50.0],
    ])
        ->and($rows[0]['windows'])->toBe($summary['windows'])
        ->and(app(ReportConfiguration::class)->savedReportOptions('retention'))
        ->toBe([$savedReport->id => 'Retention 1d and 14d']);
});

it('distinguishes historical exact, rolling, interval and recurring retention in the property timezone', function (): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Local retention',
        'slug' => 'local-retention',
        'write_key' => 'local-retention-key',
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'local-visitor',
        'first_seen_at' => CarbonImmutable::parse('2026-01-01 16:30:00+00'),
        'last_seen_at' => CarbonImmutable::parse('2026-01-20 16:00:00+00'),
    ]);

    foreach ([
        ['return', '2026-01-02 16:00:00+00'],
        ['other', '2026-01-03 16:00:00+00'],
        ['return', '2026-01-04 16:00:00+00'],
        ['return', '2026-01-20 16:00:00+00'],
    ] as [$name, $date]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $identity->id,
            'event_name' => $name,
            'event_category' => 'engagement',
            'occurred_at' => CarbonImmutable::parse($date),
        ]);
    }

    foreach ([
        ['exact_day', 2, 0],
        ['rolling', 2, 1],
        ['interval', 2, 1],
        ['recurring', 2, 0],
        ['recurring', 1, 1],
    ] as [$mode, $days, $expected]) {
        $saved = SavedSignalReport::query()->create([
            'tracked_property_id' => $property->id,
            'name' => $mode . '-' . $days,
            'slug' => $mode . '-' . $days,
            'report_type' => 'retention',
            'settings' => [
                'retention_mode' => $mode,
                'retention_windows' => [$days],
                'retention_interval_days' => 2,
                'return_event_name' => 'return',
            ],
        ]);
        $report = app(RetentionReportService::class)->report(from: '2026-01-02', until: '2026-01-06', savedReportId: $saved->id);

        expect($report['rows'][0]['cohort_date'])->toBe('2026-01-02')
            ->and($report['summary']['mode'])->toBe($mode)
            ->and($report['summary']['windows'][0]['eligible'])->toBe(1)
            ->and($report['summary']['windows'][0]['retained'])->toBe($expected);
    }
});
