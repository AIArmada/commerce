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
