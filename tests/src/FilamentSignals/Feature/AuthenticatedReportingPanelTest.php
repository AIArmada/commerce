<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsPanelTestCase;
use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsPanelUser;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DataHealth;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\EventExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportOperations;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\SignalsDashboard;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(FilamentSignalsPanelTestCase::class);

it('renders the authenticated reporting panel and guided data rather than only invoking page methods', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define('tracked-property.viewAny', static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    Gate::define(SignalPermission::ReportSchedule, static fn (): bool => true);
    config()->set('signals.http.exports_enabled', true);
    $property = TrackedProperty::query()->create(['name' => 'Panel property', 'slug' => 'panel-property']);
    $date = CarbonImmutable::now()->toDateString();

    SignalEvent::query()->create([
        'tracked_property_id' => $property->id,
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'occurred_at' => CarbonImmutable::now(),
        'path' => '/decision-evidence',
    ]);

    $this->get(SignalsDashboard::getUrl())->assertOk()
        ->assertSee('Signals Dashboard')->assertSee('Tracked property')->assertSee('Investigate conversion');

    $this->get(EventExplorer::getUrl([
        'preset' => 'content',
        'trackedPropertyId' => $property->id,
        'dateFrom' => $date,
        'dateTo' => $date,
    ]))->assertOk()->assertSee('Recorded page-view events by normalized path.')->assertSee('/decision-evidence');

    Livewire::test(EventExplorer::class, [
        'trackedPropertyId' => $property->id,
        'dateFrom' => $date,
        'dateTo' => $date,
    ])->set('preset', 'content')->assertSee('/decision-evidence')
        ->callAction('exportCsv')->assertFileDownloaded('signals-explorer.csv')
        ->callAction('exportJson')->assertFileDownloaded('signals-explorer.json');

    $this->get(DataHealth::getUrl(['trackedPropertyId' => $property->id]))->assertOk()
        ->assertSee('Panel property')->assertSee('Pending projection work')->assertSee('Freshness timestamps');

    $this->get(ReportOperations::getUrl())->assertOk()
        ->assertSee('Report Exports and Schedules')->assertSee('Schedule saved report');

    Gate::define(SignalPermission::ReportView, static fn (): bool => false);
    $this->get(EventExplorer::getUrl())->assertForbidden();
    $this->get(DataHealth::getUrl())->assertForbidden();
    $this->get(ReportOperations::getUrl())->assertForbidden();
});
