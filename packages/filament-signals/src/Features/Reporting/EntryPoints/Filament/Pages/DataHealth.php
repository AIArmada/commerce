<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Reporting\Support\DashboardScope;
use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsReportStateSanitizer;
use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\IngestionHealthRead;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

final class DataHealth extends Page
{
    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-heart';

    protected static ?string $navigationParentItem = SignalsNavigation::OPERATIONS;

    protected static ?string $title = 'Analytics Data Health';

    protected static ?string $slug = 'signals/data-health';

    protected string $view = 'filament-signals::pages.data-health';

    #[Url]
    public string $trackedPropertyId = '';

    public function mount(): void
    {
        $this->sanitizeTrackedPropertyId();
    }

    public function updatedTrackedPropertyId(): void
    {
        $this->sanitizeTrackedPropertyId();
    }

    private function sanitizeTrackedPropertyId(): void
    {
        $this->trackedPropertyId = app(SignalsReportStateSanitizer::class)
            ->sanitizeTrackedPropertyId($this->trackedPropertyId);
    }

    public static function canAccess(): bool
    {
        return (bool) config('filament-signals.features.data_health', true) && FilamentGate::allows(SignalPermission::ReportView);
    }

    public static function getNavigationGroup(): ?string
    {
        return config('filament-signals.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.data_health', 28);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('chooseProperty')
                ->label('Choose property')
                ->schema([Select::make('property')->options(app(TelemetryRead::class)->propertyOptions())->placeholder('All accessible properties')->searchable()])
                ->fillForm(['property' => $this->trackedPropertyId])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $scope = DashboardScope::fromFilters(['property' => $data['property'] ?? null]);
                    $this->trackedPropertyId = $scope->property ?? '';
                }),
            Action::make('refreshHealth')->label('Refresh snapshot')->action(function (): void {
                abort_unless(static::canAccess(), 403);
            }),
        ];
    }

    /** @return array<string, mixed> */
    public function getSnapshot(): array
    {
        abort_unless(static::canAccess(), 403);
        $scope = DashboardScope::fromFilters(['property' => $this->trackedPropertyId]);

        return app(IngestionHealthRead::class)->snapshot($scope->property);
    }

    public function propertyLabel(): string
    {
        abort_unless(static::canAccess(), 403);
        $scope = DashboardScope::fromFilters(['property' => $this->trackedPropertyId]);

        return $scope->property === null ? 'All accessible properties' : (app(TelemetryRead::class)->propertyLabel($scope->property) ?? 'Unavailable property');
    }

    public function ipTrackingDetail(string $mode): ?string
    {
        return match ($mode) {
            'truncate' => sprintf(
                'IPv4 /%d · IPv6 /%d',
                (int) config('signals.features.ip_tracking.ipv4_prefix_bits', 24),
                (int) config('signals.features.ip_tracking.ipv6_prefix_bits', 48),
            ),
            'keyed_hash' => sprintf(
                'Rotates every %d day(s)',
                (int) config('signals.features.ip_tracking.hash_rotation_days', 1),
            ),
            default => null,
        };
    }
}
