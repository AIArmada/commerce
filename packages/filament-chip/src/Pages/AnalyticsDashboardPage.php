<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Pages;

use AIArmada\Chip\Features\Collect\Api\PurchaseAnalytics;
use AIArmada\FilamentChip\Resources\PurchaseResource;
use AIArmada\FilamentChip\Support\ChipOwnerAccess;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class AnalyticsDashboardPage extends Page
{
    public static function canAccess(): bool
    {
        return ChipOwnerAccess::hasContext() && PurchaseResource::canViewAny();
    }

    public string $period = '30';

    /** @var array<string, mixed> */
    public array $metrics = [];

    /** @var array<int, array{period: string, count: int, revenue: int}> */
    public array $revenueTrend = [];

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Analytics';

    protected static ?string $title = 'Payment Analytics';

    protected static ?string $slug = 'chip/analytics';

    /** @var view-string */
    protected string $view = 'filament-chip::pages.analytics-dashboard';

    public static function getNavigationGroup(): ?string
    {
        return config('filament-chip.navigation.group', 'Payments');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-chip.pages.navigation_sort.analytics_dashboard');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $this->loadMetrics();
    }

    public function loadMetrics(): void
    {
        abort_unless(static::canAccess(), 403);

        // Livewire-exposed period is user input: accept only the supported
        // ranges so a tampered value cannot trigger unbounded scans.
        if (! in_array($this->period, ['7', '30', '90'], true)) {
            $this->period = '30';
        }

        $service = app(PurchaseAnalytics::class);
        $endDate = CarbonImmutable::now();
        $startDate = $endDate->subDays((int) $this->period);

        $this->metrics = $service->getDashboardMetrics($startDate, $endDate)->toArray();
        $this->revenueTrend = $service->getRevenueTrend($startDate, $endDate, 'day');
    }

    public function updatedPeriod(): void
    {
        $this->loadMetrics();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('period_7')
                ->label('7 Days')
                ->outlined()
                ->action(function (): void {
                    $this->period = '7';
                    $this->loadMetrics();
                }),

            Action::make('period_30')
                ->label('30 Days')
                ->outlined()
                ->action(function (): void {
                    $this->period = '30';
                    $this->loadMetrics();
                }),

            Action::make('period_90')
                ->label('90 Days')
                ->outlined()
                ->action(function (): void {
                    $this->period = '90';
                    $this->loadMetrics();
                }),

            Action::make('refresh')
                ->label('Refresh')
                ->icon(Heroicon::ArrowPath)
                ->action(fn () => $this->loadMetrics()),
        ];
    }
}
