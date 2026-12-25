<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Extensions\ConversionFunnelReportService;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('builds an owner-safe conversion funnel summary', function (): void {
    /** @var User $ownerA */
    $ownerA = User::query()->create([
        'name' => 'Funnel Owner A',
        'email' => 'funnel-owner-a@signals.test',
        'password' => 'secret',
    ]);

    /** @var User $ownerB */
    $ownerB = User::query()->create([
        'name' => 'Funnel Owner B',
        'email' => 'funnel-owner-b@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $propertyA = TrackedProperty::query()->create([
        'name' => 'Owner A Funnel Property',
        'slug' => 'owner-a-funnel-property',
        'write_key' => 'owner-a-funnel-key',
    ]);
    $propertyA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $propertyB = TrackedProperty::query()->create([
        'name' => 'Owner B Funnel Property',
        'slug' => 'owner-b-funnel-property',
        'write_key' => 'owner-b-funnel-key',
    ]);
    $propertyB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $identityA1 = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'external_id' => 'owner-a-customer-1',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 10:00:00'),
    ]);
    $identityA1->assignOwner($ownerA)->save();

    $identityA2 = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'external_id' => 'owner-a-customer-2',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 11:00:00'),
    ]);
    $identityA2->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $identityB = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'external_id' => 'owner-b-customer-1',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 12:00:00'),
    ]);
    $identityB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $startedA1 = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_identity_id' => $identityA1->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/pricing',
    ]);
    $startedA1->assignOwner($ownerA)->save();

    $startedA2 = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_identity_id' => $identityA2->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 11:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/checkout',
    ]);
    $startedA2->assignOwner($ownerA)->save();

    $completedA1 = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_identity_id' => $identityA1->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:15:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/pricing',
    ]);
    $completedA1->assignOwner($ownerA)->save();

    $paidA1 = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_identity_id' => $identityA1->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:20:00'),
        'event_name' => 'conversion.completed',
        'event_category' => 'conversion',
        'revenue_minor' => 12900,
        'path' => '/pricing',
    ]);
    $paidA1->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $startedB = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'signal_identity_id' => $identityB->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 12:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/pricing',
    ]);
    $startedB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $service = app(ConversionFunnelReportService::class);
    $summary = $service->summary($propertyA->id, '2026-03-10', '2026-03-10');
    $stages = $service->stages($propertyA->id, '2026-03-10', '2026-03-10');

    expect($service->report($propertyA->id, '2026-03-10', '2026-03-10'))
        ->toBe(['summary' => $summary, 'stages' => $stages]);

    expect($summary['started'])->toBe(2)
        ->and($summary['completed'])->toBe(1)
        ->and($summary['paid'])->toBe(1)
        ->and($summary['start_to_complete_rate'])->toBe(50.0)
        ->and($summary['complete_to_paid_rate'])->toBe(100.0)
        ->and($summary['overall_rate'])->toBe(50.0)
        ->and($summary['start_drop_off'])->toBe(1)
        ->and($summary['complete_drop_off'])->toBe(0)
        ->and($summary['revenue_minor'])->toBe(12900)
        ->and($stages)->toHaveCount(3)
        ->and($summary['started_label'])->toBe('Visited')
        ->and($summary['completed_label'])->toBe('Explored Further')
        ->and($summary['paid_label'])->toBe('Completed Outcome')
        ->and($stages[2]['label'])->toBe('Completed Outcome')
        ->and($stages[2]['revenue_minor'])->toBe(12900)
        ->and(app(TelemetryRead::class)->propertyOptions())
        ->toBe([$propertyA->id => 'Owner A Funnel Property']);
});

it('applies signal segments to conversion funnel metrics', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Funnel Segment Owner',
        'email' => 'funnel-segment-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Funnel Segment Property',
        'slug' => 'funnel-segment-property',
        'write_key' => 'funnel-segment-key',
    ]);

    $pricingIdentity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'pricing-checkout-customer',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 10:30:00'),
    ]);

    $checkoutIdentity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'checkout-direct-customer',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 11:30:00'),
    ]);

    foreach ([
        ['identity' => $pricingIdentity->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'path' => '/pricing', 'revenue_minor' => 0, 'occurred_at' => '2026-03-10 10:05:00'],
        ['identity' => $pricingIdentity->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'path' => '/pricing', 'revenue_minor' => 0, 'occurred_at' => '2026-03-10 10:10:00'],
        ['identity' => $pricingIdentity->id, 'event_name' => 'conversion.completed', 'event_category' => 'conversion', 'path' => '/pricing', 'revenue_minor' => 14900, 'occurred_at' => '2026-03-10 10:15:00'],
        ['identity' => $checkoutIdentity->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'path' => '/checkout', 'revenue_minor' => 0, 'occurred_at' => '2026-03-10 11:05:00'],
        ['identity' => $checkoutIdentity->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'path' => '/checkout', 'revenue_minor' => 0, 'occurred_at' => '2026-03-10 11:10:00'],
    ] as $eventData) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $eventData['identity'],
            'occurred_at' => CarbonImmutable::parse($eventData['occurred_at']),
            'event_name' => $eventData['event_name'],
            'event_category' => $eventData['event_category'],
            'path' => $eventData['path'],
            'revenue_minor' => $eventData['revenue_minor'],
        ]);
    }

    $segment = SignalSegment::query()->create([
        'name' => 'Pricing Journey Segment',
        'slug' => 'pricing-journey-segment',
        'conditions' => [
            ['field' => 'path', 'operator' => 'equals', 'value' => '/pricing'],
        ],
    ]);

    $summary = app(ConversionFunnelReportService::class)->summary($property->id, '2026-03-10', '2026-03-10', $segment->id);

    expect($summary['started'])->toBe(1)
        ->and($summary['completed'])->toBe(1)
        ->and($summary['paid'])->toBe(1)
        ->and($summary['revenue_minor'])->toBe(14900);
});

it('matches the configured primary outcome without requiring a conversion category', function (): void {
    config()->set('signals.defaults.primary_outcome_event_name', 'registration.completed');

    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Primary Outcome Funnel Owner',
        'email' => 'primary-outcome-funnel-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Primary Outcome Funnel Property',
        'slug' => 'primary-outcome-funnel-property',
        'write_key' => 'primary-outcome-funnel-key',
    ]);

    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'primary-outcome-funnel-visitor',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 09:30:00'),
    ]);

    foreach ([
        ['event_name' => 'page_view', 'event_category' => 'page_view', 'occurred_at' => '2026-03-10 09:00:00'],
        ['event_name' => 'page_view', 'event_category' => 'page_view', 'occurred_at' => '2026-03-10 09:05:00'],
        ['event_name' => 'registration.completed', 'event_category' => 'engagement', 'occurred_at' => '2026-03-10 09:10:00'],
    ] as $eventData) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $identity->id,
            'occurred_at' => CarbonImmutable::parse($eventData['occurred_at']),
            'event_name' => $eventData['event_name'],
            'event_category' => $eventData['event_category'],
            'revenue_minor' => 0,
        ]);
    }

    $summary = app(ConversionFunnelReportService::class)->summary($property->id, '2026-03-10', '2026-03-10');

    expect($summary['started'])->toBe(1)
        ->and($summary['completed'])->toBe(1)
        ->and($summary['paid'])->toBe(1)
        ->and($summary['paid_label'])->toBe('Completed Outcome');
});

it('uses saved funnel definitions for custom conversion funnel reports', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Saved Funnel Owner',
        'email' => 'saved-funnel-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Saved Funnel Property',
        'slug' => 'saved-funnel-property',
        'write_key' => 'saved-funnel-key',
    ]);

    $identityOne = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'saved-funnel-visitor-1',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 09:30:00'),
    ]);

    $identityTwo = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'saved-funnel-visitor-2',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 10:30:00'),
    ]);

    foreach ([
        ['identity' => $identityOne->id, 'event_name' => 'landing_viewed', 'event_category' => 'page_view', 'occurred_at' => '2026-03-10 09:00:00', 'revenue_minor' => 0],
        ['identity' => $identityOne->id, 'event_name' => 'signup_started', 'event_category' => 'engagement', 'occurred_at' => '2026-03-10 09:05:00', 'revenue_minor' => 0],
        ['identity' => $identityOne->id, 'event_name' => 'subscription_activated', 'event_category' => 'conversion', 'occurred_at' => '2026-03-10 09:15:00', 'revenue_minor' => 7900],
        ['identity' => $identityTwo->id, 'event_name' => 'landing_viewed', 'event_category' => 'page_view', 'occurred_at' => '2026-03-10 10:00:00', 'revenue_minor' => 0],
        ['identity' => $identityTwo->id, 'event_name' => 'signup_started', 'event_category' => 'engagement', 'occurred_at' => '2026-03-10 10:05:00', 'revenue_minor' => 0],
    ] as $eventData) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $eventData['identity'],
            'occurred_at' => CarbonImmutable::parse($eventData['occurred_at']),
            'event_name' => $eventData['event_name'],
            'event_category' => $eventData['event_category'],
            'revenue_minor' => $eventData['revenue_minor'],
        ]);
    }

    $savedReport = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Signup Activation Funnel',
        'slug' => 'signup-activation-funnel',
        'report_type' => 'conversion_funnel',
        'settings' => [
            'funnel_steps' => [
                [
                    'label' => 'Landing Viewed',
                    'event_name' => 'landing_viewed',
                    'event_category' => 'page_view',
                ],
                [
                    'label' => 'Signup Started',
                    'event_name' => 'signup_started',
                    'event_category' => 'engagement',
                ],
                [
                    'label' => 'Subscription Activated',
                    'event_name' => 'subscription_activated',
                    'event_category' => 'conversion',
                ],
            ],
        ],
    ]);

    $service = app(ConversionFunnelReportService::class);
    $summary = $service->summary(null, '2026-03-10', '2026-03-10', null, $savedReport->id);
    $stages = $service->stages(null, '2026-03-10', '2026-03-10', null, $savedReport->id);

    expect($summary['started'])->toBe(2)
        ->and($summary['completed'])->toBe(2)
        ->and($summary['paid'])->toBe(1)
        ->and($summary['started_label'])->toBe('Landing Viewed')
        ->and($summary['completed_label'])->toBe('Signup Started')
        ->and($summary['paid_label'])->toBe('Subscription Activated')
        ->and($summary['overall_rate'])->toBe(50.0)
        ->and($summary['revenue_minor'])->toBe(7900)
        ->and($stages)->toHaveCount(3)
        ->and($stages[0]['label'])->toBe('Landing Viewed')
        ->and($stages[1]['label'])->toBe('Signup Started')
        ->and($stages[2]['label'])->toBe('Subscription Activated')
        ->and($stages[2]['revenue_minor'])->toBe(7900)
        ->and(app(ReportConfiguration::class)->savedReportOptions('conversion_funnel'))
        ->toBe([$savedReport->id => 'Signup Activation Funnel']);
});

it('requires sequential funnel progression and allows a later valid attempt within step windows', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Sequential Funnel Owner',
        'email' => 'sequential-funnel-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Sequential Funnel Property',
        'slug' => 'sequential-funnel-property',
        'write_key' => 'sequential-funnel-key',
    ]);

    $identitySequential = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'sequential-visitor',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 09:20:00'),
    ]);

    $identitySkipped = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'skipped-visitor',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 09:30:00'),
    ]);

    $identityExpired = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'expired-visitor',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 11:30:00'),
    ]);

    foreach ([
        ['identity' => $identitySequential->id, 'event_name' => 'landing_viewed', 'event_category' => 'page_view', 'occurred_at' => '2026-03-10 09:00:00', 'revenue_minor' => 0],
        ['identity' => $identitySequential->id, 'event_name' => 'signup_started', 'event_category' => 'engagement', 'occurred_at' => '2026-03-10 09:05:00', 'revenue_minor' => 0],
        ['identity' => $identitySequential->id, 'event_name' => 'subscription_activated', 'event_category' => 'conversion', 'occurred_at' => '2026-03-10 09:10:00', 'revenue_minor' => 5400],
        ['identity' => $identitySkipped->id, 'event_name' => 'subscription_activated', 'event_category' => 'conversion', 'occurred_at' => '2026-03-10 09:15:00', 'revenue_minor' => 8800],
        ['identity' => $identityExpired->id, 'event_name' => 'landing_viewed', 'event_category' => 'page_view', 'occurred_at' => '2026-03-10 10:00:00', 'revenue_minor' => 0],
        ['identity' => $identityExpired->id, 'event_name' => 'signup_started', 'event_category' => 'engagement', 'occurred_at' => '2026-03-10 11:10:00', 'revenue_minor' => 0],
        ['identity' => $identityExpired->id, 'event_name' => 'subscription_activated', 'event_category' => 'conversion', 'occurred_at' => '2026-03-10 11:15:00', 'revenue_minor' => 9900],
        ['identity' => $identitySequential->id, 'event_name' => 'landing_viewed', 'event_category' => 'page_view', 'occurred_at' => '2026-03-10 07:00:00', 'revenue_minor' => 0],
        ['identity' => $identitySequential->id, 'event_name' => 'signup_started', 'event_category' => 'engagement', 'occurred_at' => '2026-03-10 07:05:00', 'revenue_minor' => 0],
        ['identity' => $identitySequential->id, 'event_name' => 'subscription_activated', 'event_category' => 'conversion', 'occurred_at' => '2026-03-10 09:12:00', 'revenue_minor' => 6100],
    ] as $eventData) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $eventData['identity'],
            'occurred_at' => CarbonImmutable::parse($eventData['occurred_at']),
            'event_name' => $eventData['event_name'],
            'event_category' => $eventData['event_category'],
            'revenue_minor' => $eventData['revenue_minor'],
        ]);
    }

    $savedReport = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Windowed Sequential Funnel',
        'slug' => 'windowed-sequential-funnel',
        'report_type' => 'conversion_funnel',
        'settings' => [
            'funnel_steps' => [
                [
                    'label' => 'Landing Viewed',
                    'event_name' => 'landing_viewed',
                    'event_category' => 'page_view',
                ],
                [
                    'label' => 'Signup Started',
                    'event_name' => 'signup_started',
                    'event_category' => 'engagement',
                ],
                [
                    'label' => 'Subscription Activated',
                    'event_name' => 'subscription_activated',
                    'event_category' => 'conversion',
                ],
            ],
            'step_window_minutes' => 30,
        ],
    ]);

    $service = app(ConversionFunnelReportService::class);
    $summary = $service->summary(savedReportId: $savedReport->id, from: '2026-03-10', until: '2026-03-10');
    $stages = $service->stages(savedReportId: $savedReport->id, from: '2026-03-10', until: '2026-03-10');

    expect($summary['started'])->toBe(2)
        ->and($summary['completed'])->toBe(1)
        ->and($summary['paid'])->toBe(1)
        ->and($summary['revenue_minor'])->toBe(5400)
        ->and($summary['overall_rate'])->toBe(50.0)
        ->and($stages[0]['count'])->toBe(2)
        ->and($stages[1]['count'])->toBe(1)
        ->and($stages[2]['count'])->toBe(1)
        ->and($stages[2]['revenue_minor'])->toBe(5400);
});

it('supports optional intermediate steps, explicit actor scope and total conversion windows', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Funnel Modes', 'slug' => 'funnel-modes', 'write_key' => 'funnel-modes']);
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'external_id' => 'visitor']);
    $firstSession = SignalSession::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'signal_identity_id' => $identity->id, 'started_at' => CarbonImmutable::parse('2026-03-10 09:00:00')]);
    $secondSession = SignalSession::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'signal_identity_id' => $identity->id, 'started_at' => CarbonImmutable::parse('2026-03-10 09:15:00')]);

    foreach ([[$firstSession, 'landing', '09:00:00'], [$secondSession, 'outcome', '09:15:00']] as [$session, $event, $time]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $identity->id,
            'signal_session_id' => $session->id,
            'event_name' => $event,
            'occurred_at' => CarbonImmutable::parse('2026-03-10 ' . $time),
        ]);
    }

    $settings = [
        'funnel_steps' => [
            ['label' => 'Landing', 'event_name' => 'landing'],
            ['label' => 'Optional', 'event_name' => 'optional', 'optional' => true],
            ['label' => 'Outcome', 'event_name' => 'outcome'],
        ],
        'funnel_actor' => 'identity',
        'conversion_window_minutes' => 20,
    ];
    $report = SavedSignalReport::query()->create([
        'name' => 'Funnel Modes',
        'slug' => 'funnel-modes',
        'tracked_property_id' => $property->id,
        'report_type' => 'conversion_funnel',
        'settings' => $settings,
    ]);
    $service = app(ConversionFunnelReportService::class);
    $stages = $service->stages(from: '2026-03-10', until: '2026-03-10', savedReportId: $report->id);

    expect(array_column($stages, 'count'))->toBe([1, 1, 1])
        ->and(array_column($stages, 'matched_count'))->toBe([1, 0, 1])
        ->and($stages[2]['average_duration_seconds'])->toBe(900.0);

    $report->update(['settings' => [...$settings, 'conversion_window_minutes' => 10]]);
    expect($service->summary(from: '2026-03-10', until: '2026-03-10', savedReportId: $report->id)['paid'])->toBe(0);

    $report->update(['settings' => [...$settings, 'funnel_actor' => 'session']]);
    expect($service->summary(from: '2026-03-10', until: '2026-03-10', savedReportId: $report->id)['paid'])->toBe(0);
});

it('matches unordered funnel steps with distinct events inside the complete time span', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Unordered Funnel', 'slug' => 'unordered-funnel', 'write_key' => 'unordered-funnel']);
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'external_id' => 'unordered-visitor']);

    foreach ([['outcome', '09:00:00', 4000], ['visit', '09:10:00', 0], ['visit', '09:20:00', 0]] as [$event, $time, $revenue]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $identity->id,
            'event_name' => $event,
            'occurred_at' => CarbonImmutable::parse('2026-03-10 ' . $time),
            'revenue_minor' => $revenue,
        ]);
    }

    $settings = [
        'funnel_order' => 'unordered',
        'conversion_window_minutes' => 20,
        'funnel_steps' => [
            ['label' => 'First visit', 'event_name' => 'visit'],
            ['label' => 'Optional', 'event_name' => 'optional', 'optional' => true],
            ['label' => 'Second visit', 'event_name' => 'visit'],
            ['label' => 'Outcome', 'event_name' => 'outcome'],
        ],
    ];
    $report = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Unordered Funnel',
        'slug' => 'unordered-funnel',
        'report_type' => 'conversion_funnel',
        'settings' => $settings,
    ]);
    $service = app(ConversionFunnelReportService::class);
    $stages = $service->stages(from: '2026-03-10', until: '2026-03-10', savedReportId: $report->id);

    expect(array_column($stages, 'count'))->toBe([1, 1, 1, 1])
        ->and(array_column($stages, 'matched_count'))->toBe([1, 0, 1, 1])
        ->and($stages[3]['average_duration_seconds'])->toBe(1200.0)
        ->and($stages[3]['revenue_minor'])->toBe(4000);

    $report->update(['settings' => [...$settings, 'conversion_window_minutes' => 19]]);
    expect($service->summary(from: '2026-03-10', until: '2026-03-10', savedReportId: $report->id)['paid'])->toBe(0);

    $report->update(['settings' => [...$settings, 'funnel_order' => 'ordered']]);
    expect($service->summary(from: '2026-03-10', until: '2026-03-10', savedReportId: $report->id)['paid'])->toBe(0);

    expect(fn (): bool => $report->update(['settings' => [...$settings, 'step_window_minutes' => 5]]))
        ->toThrow(InvalidArgumentException::class, 'Unordered funnels support an overall conversion window');
});

it('keeps each actor in one entry breakdown and preserves zero-count groups', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Breakdown', 'slug' => 'breakdown', 'write_key' => 'breakdown']);
    $converted = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'external_id' => 'converted']);
    $dropped = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'external_id' => 'dropped']);

    foreach ([
        [$converted, 'visit', 'search', '09:00:00', 0],
        [$converted, 'visit', 'email', '09:01:00', 0],
        [$converted, 'purchase', 'email', '09:02:00', 7000],
        [$dropped, 'visit', null, '09:00:00', 0],
    ] as [$identity, $event, $source, $time, $revenue]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $identity->id,
            'event_name' => $event,
            'source' => $source,
            'occurred_at' => CarbonImmutable::parse('2026-03-10 ' . $time),
            'revenue_minor' => $revenue,
        ]);
    }

    $report = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Breakdown',
        'slug' => 'breakdown',
        'report_type' => 'conversion_funnel',
        'settings' => [
            'funnel_breakdown' => 'source',
            'funnel_steps' => [
                ['label' => 'Visit', 'event_name' => 'visit'],
                ['label' => 'Purchase', 'event_name' => 'purchase'],
            ],
        ],
    ]);

    $stages = app(ConversionFunnelReportService::class)->stages(from: '2026-03-10', until: '2026-03-10', savedReportId: $report->id);

    expect(array_column($stages[0]['breakdown'], 'value'))->toBe([null, 'search'])
        ->and(array_column($stages[0]['breakdown'], 'count'))->toBe([1, 1])
        ->and(array_column($stages[1]['breakdown'], 'count'))->toBe([0, 1])
        ->and(array_column($stages[1]['breakdown'], 'rate_from_start'))->toBe([0.0, 100.0])
        ->and($stages[1]['breakdown'][1]['revenue'])->toBe(['MYR' => 7000])
        ->and(array_sum(array_column($stages[1]['breakdown'], 'count')))->toBe($stages[1]['count']);
});

it('preserves unavailable required goal steps and restricts property-bound goals', function (): void {
    $first = TrackedProperty::query()->create(['name' => 'First Funnel Site', 'slug' => 'first-funnel-site', 'write_key' => 'first-funnel-site']);
    $second = TrackedProperty::query()->create(['name' => 'Second Funnel Site', 'slug' => 'second-funnel-site', 'write_key' => 'second-funnel-site']);
    $goal = SignalGoal::query()->create([
        'tracked_property_id' => $first->id,
        'name' => 'First Site Goal',
        'slug' => 'first-site-goal',
        'goal_type' => 'conversion',
        'event_name' => 'purchase',
    ]);

    foreach ([$first, $second] as $property) {
        $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'external_id' => 'visitor']);

        foreach ([['visit', '09:00:00'], ['purchase', '09:01:00']] as [$event, $time]) {
            SignalEvent::query()->create(['consent_basis' => 'anonymous',
                'tracked_property_id' => $property->id,
                'signal_identity_id' => $identity->id,
                'event_name' => $event,
                'occurred_at' => CarbonImmutable::parse('2026-03-10 ' . $time),
            ]);
        }
    }

    $saved = SavedSignalReport::query()->create([
        'name' => 'Property Goal Funnel',
        'slug' => 'property-goal-funnel',
        'report_type' => 'conversion_funnel',
        'settings' => [
            'funnel_steps' => [
                ['label' => 'Visit', 'event_name' => 'visit'],
                ['label' => 'Purchase', 'step_type' => 'goal', 'goal_slug' => $goal->slug],
            ],
        ],
    ]);
    $service = app(ConversionFunnelReportService::class);

    expect(array_column($service->stages(from: '2026-03-10', until: '2026-03-10', savedReportId: $saved->id), 'count'))->toBe([2, 1]);

    $goal->update(['is_active' => false]);
    $stages = $service->stages(from: '2026-03-10', until: '2026-03-10', savedReportId: $saved->id);

    expect(array_column($stages, 'count'))->toBe([2, 0])
        ->and($stages[1]['label'])->toBe('Purchase')
        ->and($stages[1]['event_name'])->toBe('(unavailable)');
});
