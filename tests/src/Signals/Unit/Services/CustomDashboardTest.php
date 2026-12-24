<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\DashboardLayoutAdministration;
use AIArmada\Signals\Features\Reporting\Api\DashboardLayoutRead;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use Illuminate\Database\Eloquent\ModelNotFoundException;

uses(SignalsTestCase::class);

it('composes saved explorer widgets with common filters and rejects cross-owner access', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Dashboard property', 'slug' => 'dashboard-property']);
    $otherProperty = TrackedProperty::query()->create(['name' => 'Other property', 'slug' => 'dashboard-other']);
    $report = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id, 'name' => 'Events', 'slug' => 'dashboard-events',
        'report_type' => 'event_explorer', 'settings' => ['metric' => 'count', 'dimensions' => []],
    ]);
    SignalEvent::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'event_name' => 'custom.event', 'event_category' => 'engagement', 'occurred_at' => '2026-10-02T12:00:00Z']);
    $admin = app(DashboardLayoutAdministration::class);
    $read = app(DashboardLayoutRead::class);
    $widgets = [['report_id' => $report->id, 'width' => 2, 'compare' => true]];
    $id = $admin->save(null, 'Operations', $widgets);

    expect($read->options())->toBe([$id => 'Operations'])
        ->and($read->layout($id))->toEqual(['name' => 'Operations', 'widgets' => $widgets])
        ->and($read->render($id, '2026-10-02', '2026-10-02', null, null)[0]['current']['rows'][0]['value'])->toBe('1')
        ->and($read->render($id, '2026-10-02', '2026-10-02', null, null)[0]['previous']['rows'][0]['value'])->toBe('0')
        ->and($read->render($id, '2026-10-02', '2026-10-02', $otherProperty->id, null)[0])->toHaveKey('error');

    $report->update(['is_active' => false]);
    expect($read->render($id, '2026-10-02', '2026-10-02', null, null)[0])->toHaveKey('error');

    $other = User::query()->create(['name' => 'Other dashboard owner', 'email' => 'dashboard-other@example.test', 'password' => 'secret']);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($other));

    expect($read->options())->toBe([])
        ->and(fn () => $read->layout($id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $admin->delete($id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $admin->save(null, 'Forbidden', $widgets))->toThrow(ModelNotFoundException::class);
});
