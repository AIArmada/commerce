<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Widgets;

use AIArmada\Chip\Features\Payouts\Models\SendInstruction;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentChip\Widgets\Concerns\RequiresChipOwnerContext;
use Carbon\CarbonImmutable;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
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
        return $this->getPayoutsForPeriod(CarbonImmutable::now()->subDays(7));
    }

    private function getMonthPayouts(): int
    {
        return $this->getPayoutsForPeriod(CarbonImmutable::now()->startOfMonth());
    }

    private function getPayoutsForPeriod(DateTimeInterface $since): int
    {
        $totalMajor = (string) SendInstruction::query()
            ->forOwner()
            ->where('state', 'completed')
            ->where('created_at', '>=', $since)
            ->sum('amount');

        // CHIP stores Send amounts in major units; convert the aggregate once
        // at the integration boundary with explicit half-up rounding.
        $scale = 10 ** MoneyFormatter::precisionFor((string) config('filament-chip.default_currency', 'MYR'));

        return BigDecimal::of($totalMajor)->multipliedBy($scale)->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    private function getSuccessRate(): float
    {
        $counts = SendInstruction::query()->forOwner()
            ->whereIn('state', ['completed', 'rejected', 'deleted'])
            ->selectRaw('state, COUNT(*) as aggregate')
            ->groupBy('state')
            ->toBase()
            ->pluck('aggregate', 'state');

        $successful = (int) ($counts['completed'] ?? 0);
        $failed = (int) ($counts['rejected'] ?? 0) + (int) ($counts['deleted'] ?? 0);

        $total = $successful + $failed;

        if ($total === 0) {
            return 100.0;
        }

        return round(($successful / $total) * 100, 1);
    }

    private function formatCurrency(int $amountInMinorUnits): string
    {
        return MoneyFormatter::formatMinor($amountInMinorUnits, (string) config('filament-chip.default_currency', 'MYR'));
    }
}
