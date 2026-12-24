<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DataHealth;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportOperations;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRequest;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleAdministration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(FilamentSignalsTestCase::class);

it('enforces report operations authorization and requester scope', function (): void {
    $owner = User::query()->firstOrFail();
    $property = TrackedProperty::query()->create(['name' => 'Operations', 'slug' => 'operations']);
    $page = app(ReportOperations::class);
    config()->set('signals.http.exports_enabled', false);
    config()->set('filament-signals.features.report_operations', true);
    $this->actingAs($owner);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => false);
    expect(ReportOperations::canAccess())->toBeFalse()
        ->and(fn () => $page->getExports())->toThrow(HttpException::class);

    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    Gate::define(SignalPermission::ReportSchedule, static fn (): bool => true);
    $id = app(ReportExportRequest::class)->run(new AnalyticsQuery('2026-11-01', '2026-11-01', propertyId: $property->id), 'json', $owner);
    $report = SavedSignalReport::query()->create([
        'name' => 'Daily', 'slug' => 'daily-ops', 'report_type' => 'event_explorer',
        'tracked_property_id' => $property->id, 'settings' => ['metric' => 'count'],
    ]);
    $schedule = app(ReportScheduleAdministration::class)->create($owner, $report->id, 'daily', 'csv');

    expect($page->getExports())->toHaveCount(1)
        ->and($page->getExports()[0]['id'])->toBe($id)
        ->and($page->getSchedules()[0]['id'])->toBe($schedule);

    config()->set('filament-signals.features.report_operations', false);
    expect(ReportOperations::canAccess())->toBeFalse()
        ->and(fn () => $page->getExports())->toThrow(HttpException::class);
    config()->set('filament-signals.features.report_operations', true);

    $other = User::query()->create(['name' => 'Other operator', 'email' => 'other-ops@signals.test', 'password' => 'secret']);
    $this->actingAs($other);
    expect($page->getExports())->toBe([])
        ->and($page->getSchedules())->toBe([]);

    $this->actingAs($owner);
    Gate::define(SignalPermission::ReportSchedule, static fn (): bool => false);
    expect($page->getSchedules())->toBe([])
        ->and(fn () => $page->removeSchedule($schedule))->toThrow(HttpException::class);
});

it('does not expose another owner property through health filters', function (): void {
    $owner = User::query()->firstOrFail();
    $other = User::query()->create(['name' => 'Other health owner', 'email' => 'other-health@signals.test', 'password' => 'secret']);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($other));
    $property = TrackedProperty::query()->create(['name' => 'Private data health', 'slug' => 'private-health']);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    $page = app(DataHealth::class);
    $page->trackedPropertyId = $property->id;
    expect(fn () => $page->getSnapshot())->toThrow(HttpException::class);

    $page->trackedPropertyId = '';
    expect($page->getSnapshot())->toHaveKeys(['pending', 'processed_24h', 'discarded_24h', 'quarantined', 'retained_events_count', 'projections']);
});
