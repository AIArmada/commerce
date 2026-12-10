<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Widgets;

use AIArmada\CashierChip\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\FilamentCashierChip\Concerns\InteractsWithCashierChipData;
use Carbon\CarbonImmutable;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Override;

final class MRRWidget extends BaseWidget
{
    use InteractsWithCashierChipData;

    protected static ?int $sort = 1;

    #[Override]
    public static function canView(): bool
    {
        return static::hasWidgetOwnerContext();
    }

    protected function getStats(): array
    {
        $mrr = $this->calculateMRR();
        $previousMrr = $this->calculatePreviousMRR();
        $trend = $this->calculateTrend($mrr, $previousMrr);

        return [
            Stat::make('Monthly Recurring Revenue', $this->formatCurrency($mrr))
                ->description($trend['description'])
                ->descriptionIcon($trend['icon'])
                ->color($trend['color'])
                ->chart($this->getMRRChart()),
        ];
    }

    protected function getColumns(): int
    {
        return 1;
    }

    private function calculateMRR(): int
    {
        return $this->rememberWidgetValue('mrr.current', fn (): int => app(SubscriptionsApi::class)->currentMonthlyRecurringRevenue());
    }

    private function calculatePreviousMRR(): int
    {
        return $this->rememberWidgetValue('mrr.previous', fn (): int => app(SubscriptionsApi::class)->previousMonthlyRecurringRevenue(CarbonImmutable::now()->subMonth()));
    }

    /**
     * @return array{description: string, icon: Heroicon, color: string}
     */
    private function calculateTrend(int $current, int $previous): array
    {
        if ($previous === 0) {
            return [
                'description' => 'No previous data',
                'icon' => Heroicon::Minus,
                'color' => 'gray',
            ];
        }

        $percentChange = (($current - $previous) / $previous) * 100;

        if ($percentChange > 0) {
            return [
                'description' => sprintf('+%.1f%% from last month', $percentChange),
                'icon' => Heroicon::ArrowTrendingUp,
                'color' => 'success',
            ];
        }

        if ($percentChange < 0) {
            return [
                'description' => sprintf('%.1f%% from last month', $percentChange),
                'icon' => Heroicon::ArrowTrendingDown,
                'color' => 'danger',
            ];
        }

        return [
            'description' => 'No change from last month',
            'icon' => Heroicon::Minus,
            'color' => 'gray',
        ];
    }

    /**
     * @return array<int>
     */
    private function getMRRChart(): array
    {
        return $this->rememberWidgetValue('mrr.chart', fn (): array => app(SubscriptionsApi::class)->monthlyRecurringRevenueChart());
    }
}
