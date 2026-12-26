<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsPanelTestCase;
use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsPanelUser;
use AIArmada\CommerceSupport\Support\Filament\CommerceNavigation;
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
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\SessionExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\SignalsDashboard;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\VisitorExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Authorization\SignalPermission;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Support\Facades\Gate;

uses(FilamentSignalsPanelTestCase::class);

it('assigns every Signals page and resource to a navigation parent', function (): void {
    $expected = [
        SignalsDashboard::class => SignalsNavigation::OVERVIEW,
        CustomDashboards::class => SignalsNavigation::OVERVIEW,
        LiveActivityReport::class => SignalsNavigation::OVERVIEW,
        AcquisitionReport::class => SignalsNavigation::AUDIENCE,
        RetentionReport::class => SignalsNavigation::AUDIENCE,
        DevicesReport::class => SignalsNavigation::AUDIENCE,
        SignalSegmentResource::class => SignalsNavigation::AUDIENCE,
        VisitorExplorer::class => SignalsNavigation::AUDIENCE,
        SessionExplorer::class => SignalsNavigation::AUDIENCE,
        PageViewsReport::class => SignalsNavigation::BEHAVIOR,
        ContentPerformanceReport::class => SignalsNavigation::BEHAVIOR,
        JourneyReport::class => SignalsNavigation::BEHAVIOR,
        Heatmaps::class => SignalsNavigation::BEHAVIOR,
        EventExplorer::class => SignalsNavigation::BEHAVIOR,
        GoalsReport::class => SignalsNavigation::CONVERSION,
        ConversionFunnelReport::class => SignalsNavigation::CONVERSION,
        SignalGoalResource::class => SignalsNavigation::CONVERSION,
        SavedSignalReportResource::class => SignalsNavigation::OPERATIONS,
        ReportOperations::class => SignalsNavigation::OPERATIONS,
        SignalAlertRuleResource::class => SignalsNavigation::OPERATIONS,
        SignalAlertLogResource::class => SignalsNavigation::OPERATIONS,
        DataHealth::class => SignalsNavigation::OPERATIONS,
        TrackedPropertyResource::class => SignalsNavigation::TRACKING,
        SignalInteractionRuleResource::class => SignalsNavigation::TRACKING,
    ];

    foreach ($expected as $class => $parent) {
        expect($class::getNavigationParentItem())->toBe($parent, $class);
    }
});

it('groups report pages under parent items in both navigation builders', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    $this->actingAs($owner);
    Gate::define(SignalPermission::ReportView->value, static fn (): bool => true);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));

    $summarize = static function (array $groups): array {
        $summary = [];
        foreach ($groups as $group) {
            $label = $group instanceof NavigationGroup ? (string) $group->getLabel() : '';
            foreach ($group->getItems() as $item) {
                $children = [];
                foreach ($item->getChildItems() as $child) {
                    $children[] = (string) $child->getLabel();
                }
                $summary[$label][(string) $item->getLabel()] = $children;
            }
        }

        return $summary;
    };

    $managerSummary = $summarize(Filament::getPanel('signals-test')->getNavigation());
    $builderSummary = $summarize(CommerceNavigation::builder()->getNavigation());

    foreach ([$managerSummary, $builderSummary] as $summary) {
        expect(array_keys($summary['Insights'] ?? []))->toBe(['Overview', 'Audience', 'Behavior', 'Conversion', 'Operations'])
            ->and($summary['Insights']['Overview'] ?? [])->toContain('Signals Dashboard')
            ->and($summary['Insights']['Conversion'] ?? [])->toContain('Goal performance')
            ->and($summary['Insights']['Conversion'] ?? [])->toContain('Conversion Funnel')
            ->and($summary['Insights']['Behavior'] ?? [])->toContain('Page Views');
    }
});

it('tags parent navigation items and provides top-navigation submenu markup', function (): void {
    $parents = SignalsNavigation::parentItems();
    $attrs = array_map(
        static fn ($item): string => (string) ($item->getExtraAttributes()['data-signals-nav-parent'] ?? ''),
        $parents,
    );

    expect($attrs)->toBe(['overview', 'audience', 'behavior', 'conversion', 'operations', 'tracking']);

    $markup = (string) SignalsNavigation::topNavigationSubmenuMarkup();

    expect($markup)
        ->toContain('data-signals-submenu')
        ->toContain('signals-submenu-panel')
        ->toContain('data-signals-nav-parent');
});
