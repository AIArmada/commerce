<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Widgets;

use AIArmada\Chip\Features\Collect\Api\PurchaseAnalytics;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentChip\Widgets\Concerns\RequiresChipOwnerContext;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class TokenStatsWidget extends BaseWidget
{
    use RequiresChipOwnerContext;

    protected static ?int $sort = 30;

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $stats = $this->getTokenStats();

        return [
            Stat::make('Active Tokens', (string) $stats['active_tokens'])
                ->description('Recurring payment tokens')
                ->descriptionIcon(Heroicon::Key)
                ->color('success'),

            Stat::make('Token Purchases', (string) $stats['token_purchases'])
                ->description('Payments using tokens')
                ->descriptionIcon(Heroicon::ArrowPath)
                ->color('primary'),

            Stat::make('Token Revenue', $this->formatCurrency($stats['token_revenue']))
                ->description('Revenue from recurring')
                ->descriptionIcon(Heroicon::Banknotes)
                ->color('info'),
        ];
    }

    protected function getColumns(): int
    {
        return 3;
    }

    /**
     * @return array{active_tokens: int, token_purchases: int, token_revenue: int}
     */
    private function getTokenStats(): array
    {
        return app(PurchaseAnalytics::class)->tokenStats();
    }

    private function formatCurrency(int $amountInCents): string
    {
        return MoneyFormatter::formatMinor($amountInCents, config('filament-chip.default_currency', 'MYR'));
    }
}
