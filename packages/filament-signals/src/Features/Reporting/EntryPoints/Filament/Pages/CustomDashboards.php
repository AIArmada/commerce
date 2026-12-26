<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\FormatsSignalsReportValues;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\InteractsWithSignalsDateRange;
use AIArmada\FilamentSignals\Platform\SignalsNavigation;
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
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/** @property-read array<string, string> $propertyLabels */
final class CustomDashboards extends Page
{
    use FormatsSignalsReportValues;
    use InteractsWithSignalsDateRange;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Custom Dashboards';

    protected static ?string $navigationParentItem = SignalsNavigation::OVERVIEW;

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
        $this->sanitizeDashboardId();
    }

    public function updatedDashboardId(): void
    {
        $this->sanitizeDashboardId();
    }

    private function sanitizeDashboardId(): void
    {
        if ($this->dashboardId === '') {
            return;
        }

        try {
            if (! Str::isUuid($this->dashboardId)) {
                throw new InvalidArgumentException('Invalid dashboard identifier.');
            }

            app(DashboardLayoutRead::class)->layout($this->dashboardId);
        } catch (InvalidArgumentException | ModelNotFoundException | AuthorizationException) {
            $this->dashboardId = '';
        }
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

    /** @return array<string, string> */
    #[Computed]
    public function propertyLabels(): array
    {
        return app(TelemetryRead::class)->propertyOptions();
    }

    protected function getHeaderActions(): array
    {
        $read = app(DashboardLayoutRead::class);

        return [
            ...$this->getDateRangeHeaderActions($this->propertyLabels, app(SegmentOptions::class)->getSegmentOptions()),
            Action::make('chooseDashboard')->label('Choose dashboard')
                ->schema([Select::make('dashboard_id')->options($read->options())->required()->searchable()])
                ->fillForm(['dashboard_id' => $this->dashboardId])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $dashboardId = (string) $data['dashboard_id'];

                    try {
                        app(DashboardLayoutRead::class)->layout($dashboardId);
                    } catch (InvalidArgumentException | ModelNotFoundException | AuthorizationException) {
                        Notification::make()->title('The selected dashboard is unavailable.')->danger()->send();

                        return;
                    }

                    $this->dashboardId = $dashboardId;
                }),
            Action::make('createDashboard')->label('Create dashboard')
                ->visible(fn (): bool => $this->canManage())
                ->schema($this->layoutFields())
                ->action(fn (array $data) => $this->saveLayout(null, $data)),
            Action::make('editDashboard')->label('Edit layout')
                ->visible(fn (): bool => $this->dashboardId !== '' && $this->canManage())
                ->schema($this->layoutFields())
                ->fillForm(function (): array {
                    try {
                        return $this->dashboardId === '' ? [] : app(DashboardLayoutRead::class)->layout($this->dashboardId);
                    } catch (InvalidArgumentException | ModelNotFoundException | AuthorizationException) {
                        return [];
                    }
                })
                ->action(fn (array $data) => $this->saveLayout($this->dashboardId, $data)),
            Action::make('deleteDashboard')->label('Delete dashboard')->color('danger')->requiresConfirmation()
                ->visible(fn (): bool => $this->dashboardId !== '' && $this->canManage())
                ->action(function (): void {
                    abort_unless($this->canManage(), 403);

                    try {
                        app(DashboardLayoutAdministration::class)->delete($this->dashboardId);
                        Notification::make()->title('Dashboard deleted.')->success()->send();
                    } catch (InvalidArgumentException | ModelNotFoundException | AuthorizationException) {
                        Notification::make()->title('The dashboard is already unavailable.')->danger()->send();
                    }

                    $this->dashboardId = '';
                }),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function getWidgets(): array
    {
        abort_unless(static::canAccess(), 403);

        if ($this->dashboardId === '') {
            return [];
        }

        try {
            return app(DashboardLayoutRead::class)->render($this->dashboardId, $this->dateFrom, $this->dateTo, $this->trackedPropertyId ?: null, $this->signalSegmentId ?: null);
        } catch (InvalidArgumentException | ModelNotFoundException | AuthorizationException) {
            return [];
        }
    }

    private function canManage(): bool
    {
        return static::canAccess() && FilamentGate::allows(SignalPermission::DashboardManage);
    }

    /** @param array<string, mixed> $data */
    private function saveLayout(?string $id, array $data): void
    {
        abort_unless($this->canManage(), 403);

        try {
            $this->dashboardId = app(DashboardLayoutAdministration::class)->save($id, (string) $data['name'], array_values($data['widgets']));
        } catch (InvalidArgumentException | ModelNotFoundException | AuthorizationException $exception) {
            Notification::make()->title('The dashboard could not be saved.')->body($exception->getMessage())->danger()->send();
        }
    }

    /** @return list<Component> */
    private function layoutFields(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(100),
            Repeater::make('widgets')->minItems(1)->maxItems(12)->required()->schema([
                Select::make('report_id')->label('Saved report')->helperText('Choose an active report. The dashboard sets its date range.')->options(function (Get $get): array {
                    $options = app(ReportConfiguration::class)->savedReportOptions();
                    $current = $get('report_id');

                    if (is_string($current) && $current !== '' && ! array_key_exists($current, $options)) {
                        $options[$current] = 'Unavailable or inactive saved report';
                    }

                    return $options;
                })->searchable()->required(),
                Select::make('width')->options(['1' => 'Half width', '2' => 'Full width'])->default('1')->required(),
                Toggle::make('compare')->label('Compare previous period')->default(false),
            ])->columns(3)->reorderable(),
        ];
    }
}
