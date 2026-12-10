<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Widgets;

use AIArmada\Chip\Features\Payouts\Api\SendInstructionOperations;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentChip\Widgets\Concerns\RequiresChipOwnerContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class PayoutStatsWidget extends BaseWidget
{
    use RequiresChipOwnerContext;

    protected static ?int $sort = 10;

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $todayPayouts = $this->getTodayPayouts();
        $weekPayouts = $this->getWeekPayouts();
        $monthPayouts = $this->getMonthPayouts();
        $successRate = $this->getSuccessRate();

        return [
            Stat::make('Today\'s Payouts', $this->formatCurrency($todayPayouts))
                ->description('Sent today')
                ->descriptionIcon(Heroicon::Banknotes)
                ->color('success'),

            Stat::make('This Week', $this->formatCurrency($weekPayouts))
                ->description('Last 7 days')
                ->descriptionIcon(Heroicon::CalendarDays)
                ->color('primary'),

            Stat::make('This Month', $this->formatCurrency($monthPayouts))
                ->description('Current month')
                ->descriptionIcon(Heroicon::Calendar)
                ->color('info'),

            Stat::make('Success Rate', sprintf('%s%%', $successRate))
                ->description('Completed vs failed')
                ->descriptionIcon(Heroicon::ChartBar)
                ->color($successRate >= 90 ? 'success' : ($successRate >= 70 ? 'warning' : 'danger')),
        ];
    }

    protected function getColumns(): int
    {
        return 4;
    }

    private function getTodayPayouts(): int
    {
        return $this->getPayoutsForPeriod(CarbonImmutable::now()->startOfDay());
    }

    private function getWeekPayouts(): int
    {
        return $this->getPayoutsForPeriod(CarbonImmutable::now()->startOfMinute()->subDays(7));
    }

    private function getMonthPayouts(): int
    {
        return $this->getPayoutsForPeriod(CarbonImmutable::now()->startOfMonth());
    }

    private function getPayoutsForPeriod(DateTimeInterface $since): int
    {
        $cacheKey = 'filament-chip.payout-total.' . $since->getTimestamp() . '.' . (string) config('filament-chip.default_currency', 'MYR');

        return OwnerCache::remember(
            OwnerContext::resolve(),
            $cacheKey,
            60,
            fn (): int => app(SendInstructionOperations::class)->payoutTotalSince(
                CarbonImmutable::instance($since),
                (string) config('filament-chip.default_currency', 'MYR'),
            ),
        );
    }

    private function getSuccessRate(): float
    {
        return OwnerCache::remember(
            OwnerContext::resolve(),
            'filament-chip.payout-success-rate',
            60,
            fn (): float => app(SendInstructionOperations::class)->payoutSuccessRate(),
        );
    }

    private function formatCurrency(int $amountInMinorUnits): string
    {
        return MoneyFormatter::formatMinor($amountInMinorUnits, (string) config('filament-chip.default_currency', 'MYR'));
    }
}
