<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals;

use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources as Alerts;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources as Setup;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\FilamentSignals\Features\Reporting\Support\DashboardScope;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Illuminate\Contracts\View\View;
use Livewire\Livewire;

final class SignalsNavigation
{
    private const GROUPS = [
        'Overview' => [Pages\SignalsDashboard::class, Pages\CustomDashboards::class, Pages\LiveActivityReport::class],
        'Audience' => [Pages\AcquisitionReport::class, Pages\RetentionReport::class, Pages\DevicesReport::class, Setup\SignalSegmentResource::class, Pages\VisitorExplorer::class, Pages\SessionExplorer::class],
        'Behavior' => [Pages\PageViewsReport::class, Pages\ContentPerformanceReport::class, Pages\JourneyReport::class, Pages\Heatmaps::class, Pages\EventExplorer::class],
        'Conversion' => [Pages\GoalsReport::class, Pages\ConversionFunnelReport::class, Setup\SignalGoalResource::class],
        'Operations' => [SavedSignalReportResource::class, Pages\ReportOperations::class, Alerts\SignalAlertRuleResource::class, Alerts\SignalAlertLogResource::class, Pages\DataHealth::class],
        'Tracking' => [Setup\TrackedPropertyResource::class, Setup\SignalInteractionRuleResource::class],
    ];

    /** @param array<int, class-string> $registered */
    public function render(array $registered): View
    {
        $current = Livewire::current();
        $scope = $this->scope($current);
        $groups = [];
        $activeGroup = null;
        foreach (self::GROUPS as $group => $destinations) {
            foreach ($destinations as $destination) {
                if (! in_array($destination, $registered, true) || ! $destination::shouldRegisterNavigation() || ! $destination::canAccess()) {
                    continue;
                }

                $active = $current instanceof $destination || ($current instanceof Page && $current::getResource() === $destination);
                if ($active) {
                    $activeGroup = $group;
                }

                $groups[$group][] = [
                    'active' => $active,
                    'label' => $destination::getNavigationLabel(),
                    'icon' => $destination::getNavigationIcon(),
                    'url' => is_subclass_of($destination, Resource::class)
                        ? $destination::getUrl()
                        : $destination::getUrl($this->parameters($destination, $scope)),
                ];
            }
        }

        $shortcuts = [];
        if ($current instanceof Pages\GoalsReport || $current instanceof Pages\SignalsDashboard || $current instanceof Pages\ConversionFunnelReport) {
            if (config('filament-signals.features.goals', true)
                && in_array(Setup\SignalGoalResource::class, $registered, true)
                && Setup\SignalGoalResource::canCreate()) {
                $shortcuts['New goal'] = Setup\SignalGoalResource::getUrl('create', ['property' => $scope['trackedPropertyId'] ?? null]);
            }
            if (config('filament-signals.features.saved_reports', true)
                && in_array(SavedSignalReportResource::class, $registered, true)
                && in_array(Pages\ConversionFunnelReport::class, $registered, true)
                && Pages\ConversionFunnelReport::shouldRegisterNavigation()
                && SavedSignalReportResource::canCreate()) {
                $shortcuts['New funnel'] = SavedSignalReportResource::getUrl('create', [
                    'type' => 'conversion_funnel',
                    'property' => $scope['trackedPropertyId'] ?? null,
                    'segment' => $scope['signalSegmentId'] ?? null,
                ]);
            }
        }

        return view('filament-signals::partials.navigation', compact('groups', 'activeGroup', 'shortcuts'));
    }

    /** @return array<string, string> */
    private function scope(mixed $current): array
    {
        if ($current instanceof Pages\SignalsDashboard) {
            $scope = DashboardScope::fromFilters($current->filters);

            return ['trackedPropertyId' => $scope->property ?? '', 'dateFrom' => $scope->from->toDateString(), 'dateTo' => $scope->to->toDateString()];
        }

        if ($current instanceof Pages\ReportPage || $current instanceof Pages\CustomDashboards || $current instanceof Pages\Heatmaps) {
            return ['trackedPropertyId' => $current->trackedPropertyId, 'signalSegmentId' => $current->signalSegmentId, 'dateFrom' => $current->dateFrom, 'dateTo' => $current->dateTo];
        }

        return [];
    }

    /**
     * @param  array<string, string>  $scope
     * @return array<string, string>
     */
    private function parameters(string $destination, array $scope): array
    {
        if ($destination === Pages\DataHealth::class) {
            return ['trackedPropertyId' => $scope['trackedPropertyId'] ?? ''];
        }

        return is_subclass_of($destination, Pages\ReportPage::class) || in_array($destination, [Pages\Heatmaps::class, Pages\CustomDashboards::class], true)
            ? array_filter($scope)
            : [];
    }
}
