<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\Extensions;

use AIArmada\FilamentSignals\Contracts\AdminPanelContribution as ContributionContract;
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

final class AdminPanelContribution implements ContributionContract
{
    public function pages(): array
    {
        return array_filter([
            0 => config('filament-signals.features.dashboard', true) ? SignalsDashboard::class : null,
            1 => config('filament-signals.features.page_views', true) ? PageViewsReport::class : null,
            2 => config('filament-signals.features.conversion_funnel', true) ? ConversionFunnelReport::class : null,
            3 => config('filament-signals.features.acquisition', true) ? AcquisitionReport::class : null,
            4 => config('filament-signals.features.journeys', true) ? JourneyReport::class : null,
            5 => config('filament-signals.features.retention', true) ? RetentionReport::class : null,
            6 => config('filament-signals.features.content_performance', true) ? ContentPerformanceReport::class : null,
            7 => config('filament-signals.features.live_activity', true) ? LiveActivityReport::class : null,
            8 => config('filament-signals.features.goals_report', true) ? GoalsReport::class : null,
            9 => config('filament-signals.features.devices_report', true) ? DevicesReport::class : null,
            10 => config('filament-signals.features.event_explorer', true) ? EventExplorer::class : null,
            11 => config('filament-signals.features.visitor_explorer', false) ? VisitorExplorer::class : null,
            12 => config('filament-signals.features.session_explorer', false) ? SessionExplorer::class : null,
            13 => config('filament-signals.features.custom_dashboards', true) ? CustomDashboards::class : null,
            14 => config('filament-signals.features.data_health', true) ? DataHealth::class : null,
            15 => config('filament-signals.features.report_operations', true) ? ReportOperations::class : null,
            16 => config('filament-signals.features.heatmaps', true) ? Heatmaps::class : null,
        ], static fn (?string $class): bool => $class !== null);
    }

    public function resources(): array
    {
        return array_filter([
            self::SAVED_REPORT => config('filament-signals.features.saved_reports', true) ? SavedSignalReportResource::class : null,
        ], static fn (?string $class): bool => $class !== null);
    }
}
