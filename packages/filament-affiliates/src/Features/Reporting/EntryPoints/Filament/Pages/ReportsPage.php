<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\Affiliates\Authorization\AffiliatePermission;
use AIArmada\Affiliates\Features\Reporting\Api\ReportingApi;
use AIArmada\CommerceSupport\Authorization\FilamentGate;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Throwable;
use UnitEnum;

/**
 * @property-read Schema $form
 */
final class ReportsPage extends Page implements HasForms
{
    use InteractsWithForms;

    public ?string $period = 'month';

    public ?string $startDate = null;

    public ?string $endDate = null;

    /** @var array<string, mixed> */
    public array $reportData = [];

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationLabel = 'Reports';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-affiliates.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-affiliates.pages.navigation_sort.reports', 10);
    }

    public static function canAccess(): bool
    {
        return FilamentGate::allows(AffiliatePermission::ViewAnalytics);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /** @var view-string */
    protected string $view = 'filament-affiliates::pages.reports';

    public function mount(): void
    {
        $this->form->fill([
            'period' => 'month',
        ]);

        $this->generateReport();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->schema([
            Grid::make(4)
                ->schema([
                    Forms\Components\Select::make('period')
                        ->options([
                            'week' => 'Last 7 Days',
                            'month' => 'Last 30 Days',
                            'quarter' => 'Last 90 Days',
                            'year' => 'Last Year',
                            'custom' => 'Custom Range',
                        ])
                        ->default('month')
                        ->live()
                        ->afterStateUpdated(fn () => $this->generateReport()),

                    Forms\Components\DatePicker::make('startDate')
                        ->label('Start Date')
                        ->visible(fn (Get $get) => $get('period') === 'custom')
                        ->afterStateUpdated(fn () => $this->generateReport()),

                    Forms\Components\DatePicker::make('endDate')
                        ->label('End Date')
                        ->visible(fn (Get $get) => $get('period') === 'custom')
                        ->afterStateUpdated(fn () => $this->generateReport()),
                ]),
        ]);
    }

    public function generateReport(): void
    {
        $service = app(ReportingApi::class);
        $now = CarbonImmutable::now();

        $startDate = match ($this->period) {
            'week' => $now->subWeek(),
            'month' => $now->subMonth(),
            'quarter' => $now->subQuarter(),
            'year' => $now->subYear(),
            'custom' => $this->parseCustomDate($this->startDate)?->startOfDay() ?? $now->subMonth(),
            default => $now->subMonth(),
        };

        $endDate = $this->period === 'custom'
            ? ($this->parseCustomDate($this->endDate)?->endOfDay() ?? $now)
            : $now;

        if ($endDate->lt($startDate)) {
            [$startDate, $endDate] = [$endDate->startOfDay(), $startDate->endOfDay()];
        }

        $endDate = $endDate->min($now);

        $this->reportData = [
            'summary' => $service->getSummary($startDate, $endDate),
            'top_affiliates' => $service->getTopAffiliates($startDate, $endDate, 10),
            'conversion_trend' => $service->getConversionTrend($startDate, $endDate),
            'traffic_sources' => $service->getTrafficSources($startDate, $endDate),
        ];
    }

    private function parseCustomDate(?string $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    public function getViewData(): array
    {
        return [
            'reportData' => $this->reportData,
        ];
    }
}
