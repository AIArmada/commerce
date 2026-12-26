<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\InteractsWithSignalsDateRange;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\DashboardLayoutAdministration;
use AIArmada\Signals\Features\Reporting\Api\DashboardLayoutRead;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\SegmentOptions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;

final class CustomDashboards extends Page
{
    use InteractsWithSignalsDateRange;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Custom Dashboards';

    protected static ?string $title = 'Custom Dashboards';

    protected static ?string $slug = 'signals/custom-dashboards';

    protected string $view = 'filament-signals::pages.custom-dashboards';

    #[Url]
    public string $dashboardId = '';

    #[Url]
    public string $dateFrom = '';

    #[Url]
    public string $dateTo = '';

    #[Url]
    public string $trackedPropertyId = '';

    #[Url]
    public string $signalSegmentId = '';

    public function mount(): void
    {
        $this->initializeDefaultDateRange();
    }

    public static function canAccess(): bool
    {
        return (bool) config('filament-signals.features.custom_dashboards', true) && FilamentGate::allows(SignalPermission::ReportView);
    }

    public static function getNavigationGroup(): ?string
    {
        return config('filament-signals.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.custom_dashboards', 27);
    }

    protected function getHeaderActions(): array
    {
        $read = app(DashboardLayoutRead::class);

        return [
            ...$this->getDateRangeHeaderActions(app(TelemetryRead::class)->propertyOptions(), app(SegmentOptions::class)->getSegmentOptions()),
            Action::make('chooseDashboard')->label('Choose dashboard')
                ->schema([Select::make('dashboard_id')->options($read->options())->required()->searchable()])
                ->fillForm(['dashboard_id' => $this->dashboardId])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    app(DashboardLayoutRead::class)->layout((string) $data['dashboard_id']);
                    $this->dashboardId = (string) $data['dashboard_id'];
                }),
            Action::make('createDashboard')->label('Create dashboard')
                ->visible(fn (): bool => $this->canManage())
                ->schema($this->layoutFields())
                ->action(fn (array $data) => $this->saveLayout(null, $data)),
            Action::make('editDashboard')->label('Edit layout')
                ->visible(fn (): bool => $this->dashboardId !== '' && $this->canManage())
                ->schema($this->layoutFields())
                ->fillForm(fn (): array => $this->dashboardId === '' ? [] : app(DashboardLayoutRead::class)->layout($this->dashboardId))
                ->action(fn (array $data) => $this->saveLayout($this->dashboardId, $data)),
            Action::make('deleteDashboard')->label('Delete dashboard')->color('danger')->requiresConfirmation()
                ->visible(fn (): bool => $this->dashboardId !== '' && $this->canManage())
                ->action(function (): void {
                    abort_unless($this->canManage(), 403);
                    app(DashboardLayoutAdministration::class)->delete($this->dashboardId);
                    $this->dashboardId = '';
                }),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function getWidgets(): array
    {
        abort_unless(static::canAccess(), 403);

        return $this->dashboardId === '' ? [] : app(DashboardLayoutRead::class)->render($this->dashboardId, $this->dateFrom, $this->dateTo, $this->trackedPropertyId ?: null, $this->signalSegmentId ?: null);
    }

    public function explorerUrl(string $reportId, ?string $propertyId, ?string $segmentId): string
    {
        abort_unless(static::canAccess() && EventExplorer::canAccess(), 403);

        return EventExplorer::getUrl(['savedReportId' => $reportId, 'dateFrom' => $this->dateFrom, 'dateTo' => $this->dateTo, 'trackedPropertyId' => $propertyId ?? '', 'signalSegmentId' => $segmentId ?? '']);
    }

    private function canManage(): bool
    {
        return static::canAccess() && FilamentGate::allows(SignalPermission::DashboardManage);
    }

    /** @param array<string, mixed> $data */
    private function saveLayout(?string $id, array $data): void
    {
        abort_unless($this->canManage(), 403);
        $this->dashboardId = app(DashboardLayoutAdministration::class)->save($id, (string) $data['name'], array_values($data['widgets']));
    }

    /** @return list<Component> */
    private function layoutFields(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(100),
            Repeater::make('widgets')->minItems(1)->maxItems(12)->required()->schema([
                Select::make('report_id')->label('Saved Explorer report')->helperText('Widgets use active Event Explorer reports.')->options(app(ReportConfiguration::class)->savedReportOptions('event_explorer'))->searchable()->required(),
                Select::make('width')->options(['1' => 'Half width', '2' => 'Full width'])->default('1')->required(),
                Toggle::make('compare')->label('Compare previous period')->default(false),
            ])->columns(3)->reorderable(),
        ];
    }
}
