<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Alerts\Api\AlertDashboardWidgets;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Widgets\EventTrendWidget;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Widgets\SignalsStatsWidget;
use AIArmada\FilamentSignals\Features\Reporting\Support\DashboardScope;
use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsDateRangePreset;
use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

final class SignalsDashboard extends Dashboard
{
    use HasFiltersForm;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?string $navigationParentItem = SignalsNavigation::OVERVIEW;

    protected static ?string $title = 'Signals Dashboard';

    protected static ?string $slug = 'signals';

    /**
     * Never inherit the Dashboard default route path of "/": a plugin
     * dashboard must not claim the panel home route, or every user lands
     * on this gated page (403 for anyone without its ability) instead of
     * the panel redirect.
     */
    protected static string $routePath = '/signals';

    public static function getNavigationGroup(): ?string
    {
        return config('filament-signals.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.dashboard', 10);
    }

    public static function canAccess(): bool
    {
        return FilamentGate::allows(SignalPermission::ReportView);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('filament-signals.features.dashboard', true)
            && static::canAccess();
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('property')
                ->label('Tracked property')
                ->options(fn (): array => app(TelemetryRead::class)->propertyOptions())
                ->placeholder('All accessible properties')
                ->searchable(),
            Select::make('preset')
                ->label('Date preset')
                ->options(SignalsDateRangePreset::options())
                ->placeholder('Custom range')
                ->live()
                ->afterStateUpdated(static function (?string $state, Set $set): void {
                    $preset = $state === null ? null : SignalsDateRangePreset::tryFrom($state);

                    if ($preset === null) {
                        return;
                    }

                    $range = $preset->resolve();
                    $set('from', $range['from']);
                    $set('to', $range['to']);
                }),
            DatePicker::make('from')
                ->label('From')
                ->default(fn (): string => CarbonImmutable::now()->subDays(29)->toDateString())
                ->required()
                ->live()
                ->afterStateUpdated(static fn (Set $set) => $set('preset', null)),
            DatePicker::make('to')
                ->label('To')
                ->default(fn (): string => CarbonImmutable::now()->toDateString())
                ->required()
                ->live()
                ->afterStateUpdated(static fn (Set $set) => $set('preset', null)),
            Toggle::make('compare')->label('Compare previous period')->default(true),
        ]);
    }

    protected function getHeaderActions(): array
    {
        $actions = [];

        foreach ([
            'conversion_funnel' => ['label' => 'Investigate conversion', 'page' => ConversionFunnelReport::class],
            'acquisition' => ['label' => 'Investigate acquisition', 'page' => AcquisitionReport::class],
            'retention' => ['label' => 'Investigate retention', 'page' => RetentionReport::class],
            'event_explorer' => ['label' => 'Explore more metrics', 'page' => EventExplorer::class],
        ] as $key => $report) {
            if (! config('filament-signals.features.' . $key, true) || ! $report['page']::canAccess()) {
                continue;
            }

            $actions[] = Action::make($key)
                ->label($report['label'])
                ->outlined()
                ->url(function () use ($report): string {
                    $scope = DashboardScope::fromFilters($this->filters);

                    return $report['page']::getUrl([
                        'trackedPropertyId' => $scope->property ?? '',
                        'dateFrom' => $scope->from->toDateString(),
                        'dateTo' => $scope->to->toDateString(),
                    ]);
                });
        }

        if (DataHealth::canAccess()) {
            $actions[] = Action::make('dataHealth')->label('Check data freshness')->outlined()
                ->url(fn (): string => DataHealth::getUrl(['trackedPropertyId' => DashboardScope::fromFilters($this->filters)->property ?? '']));
        }

        return $actions;
    }

    public function getColumns(): array
    {
        return [
            'md' => 2,
            'xl' => 4,
        ];
    }

    public function getWidgets(): array
    {
        $widgets = [];

        if (config('filament-signals.features.widgets', true)) {
            $widgets[] = SignalsStatsWidget::class;
        }

        if (config('filament-signals.features.trend_chart', true)) {
            $widgets[] = EventTrendWidget::class;
        }

        if (config('filament-signals.features.pending_alerts_widget', true)
            && config('filament-signals.features.alert_logs', true)) {
            array_push($widgets, ...app(AlertDashboardWidgets::class)->widgets());
        }

        return $widgets;
    }
}
