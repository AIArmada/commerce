<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertLogResource;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertRuleResource;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalInteractionRuleResource;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalSegmentResource;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\AcquisitionReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ContentPerformanceReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ConversionFunnelReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\CustomDashboards;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DataHealth;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DevicesReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\EventExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\GoalsReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Heatmaps;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\JourneyReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\LiveActivityReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\PageViewsReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportOperations;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\RetentionReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\SignalsDashboard;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\FilamentSignals\FilamentSignalsPlugin;
use AIArmada\FilamentSignals\Http\Middleware\ConfigureFilamentSignalsRequest;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Route;
use Mockery\MockInterface;

uses(FilamentSignalsTestCase::class);

afterEach(function (): void {
    Mockery::close();
});

it('registers the dashboard, report pages, and tracked property resource', function (): void {
    /** @var Panel&MockInterface $panel */
    $panel = Mockery::mock(Panel::class);
    $renderHook = null;
    $panel->shouldReceive('navigationItems')
        ->once()
        ->with(Mockery::on(fn (array $items): bool => collect($items)->every(fn (NavigationItem $item): bool => $item instanceof NavigationItem)
            && collect($items)->map(fn (NavigationItem $item): string => (string) $item->getLabel())->all() === ['Overview', 'Audience', 'Behavior', 'Conversion', 'Operations', 'Tracking']
            && collect($items)->every(fn (NavigationItem $item): bool => $item->getGroup() === 'Insights')
            && collect($items)->every(fn (NavigationItem $item): bool => array_key_exists('data-signals-nav-parent', $item->getExtraAttributes()))))
        ->andReturnSelf();
    $panel->shouldReceive('renderHook')
        ->once()
        ->with(PanelsRenderHook::HEAD_END, Mockery::on(function (Closure $hook) use (&$renderHook): bool {
            $renderHook = $hook;

            return true;
        }))
        ->andReturnSelf();
    $panel->shouldReceive('hasTopNavigation')
        ->twice()
        ->andReturn(true, false);
    $panel->shouldReceive('middleware')
        ->once()
        ->with([ConfigureFilamentSignalsRequest::class], true)
        ->andReturnSelf();
    $panelRoutes = null;
    $panel->shouldReceive('authenticatedTenantRoutes')
        ->once()
        ->with(Mockery::on(function (Closure $routes) use (&$panelRoutes): bool {
            $panelRoutes = $routes;

            return true;
        }))
        ->andReturnSelf();
    $panel->shouldReceive('pages')
        ->once()
        ->with(Mockery::on(fn (array $pages): bool => $pages === [SignalsDashboard::class, PageViewsReport::class, ConversionFunnelReport::class, AcquisitionReport::class, JourneyReport::class, RetentionReport::class, ContentPerformanceReport::class, LiveActivityReport::class, GoalsReport::class, DevicesReport::class, EventExplorer::class, CustomDashboards::class, DataHealth::class, ReportOperations::class, Heatmaps::class]))
        ->andReturnSelf();
    $panel->shouldReceive('resources')
        ->once()
        ->with([TrackedPropertyResource::class, SignalGoalResource::class, SignalSegmentResource::class, SavedSignalReportResource::class, SignalAlertRuleResource::class, SignalAlertLogResource::class, SignalInteractionRuleResource::class])
        ->andReturnSelf();

    app(FilamentSignalsPlugin::class)->register($panel);

    expect($renderHook)->toBeInstanceOf(Closure::class)
        ->and((string) $renderHook())->toContain('data-signals-submenu')
        ->and((string) $renderHook())->toBe('');

    expect($panelRoutes)->toBeInstanceOf(Closure::class);
    $panelRoutes();
    Route::getRoutes()->refreshNameLookups();

    $preservedRoute = Route::getRoutes()->getByName('filament-signals.heatmap-snapshot');

    expect($preservedRoute)->not->toBeNull()
        ->and(Route::getRoutes()->getByName('filament.signals-test.filament-signals.heatmap-snapshot'))->toBeNull()
        ->and($preservedRoute?->uri())->toBe('filament-signals/heatmap-snapshots/{snapshot}')
        ->and($preservedRoute?->gatherMiddleware())->toContain('signed');
});
