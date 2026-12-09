<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Widgets;

use AIArmada\Cart\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\Cart\Support\CartMoney;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\FilamentCart\Resources\CartResource;
use AIArmada\FilamentCart\Support\OwnerScopedCacheContext;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class CartStatsWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return CartResource::canViewAny();
    }

    protected ?string $pollingInterval = '30s';

    protected int | string | array $columnSpan = 'full';

    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $snapshots = app(SnapshotsApi::class);
        $context = OwnerScopedCacheContext::for(
            'filament-cart.stats',
            $snapshots->includeGlobalRecords(),
            $snapshots->ownerScopingEnabled(),
        );

        /** @var array<int, Stat> $stats */
        $stats = OwnerCache::remember($context->owner, $context->key, 60, fn (): array => $this->buildStats());

        return $stats;
    }

    /**
     * @return array<int, Stat>
     */
    private function buildStats(): array
    {
        $stats = app(SnapshotsApi::class)->cartStats();

        return [
            Stat::make('Active Carts', (string) $stats->activeCarts)
                ->description("{$stats->cartsWithItems} with items")
                ->descriptionIcon(Heroicon::OutlinedShoppingCart)
                ->chart(array_map(static fn (int $value): float => (float) $value, $stats->activeChart))
                ->color('primary'),

            Stat::make('Checkouts', (string) $stats->checkoutsInProgress)
                ->description('In progress')
                ->descriptionIcon(Heroicon::OutlinedCreditCard)
                ->color('success'),

            Stat::make('Recent Abandonments', (string) $stats->recentAbandonments)
                ->description($this->getAbandonmentRate($stats->checkoutsStarted24h, $stats->abandoned24h) . '% rate (24h)')
                ->descriptionIcon(Heroicon::OutlinedExclamationTriangle)
                ->color($stats->recentAbandonments > 0 ? 'warning' : 'gray'),

            $this->totalValueStat($stats->totalsByCurrency, $stats->highValueCarts),
        ];
    }

    protected function getColumns(): int
    {
        return 4;
    }

    private function getAbandonmentRate(int $checkoutsStarted, int $abandoned): string
    {
        if ($checkoutsStarted === 0) {
            return '0';
        }

        return number_format(($abandoned / $checkoutsStarted) * 100, 1);
    }

    /**
     * @param  list<array{currency: ?string, total: int}>  $totalsByCurrency
     */
    private function totalValueStat(array $totalsByCurrency, int $highValueCarts): Stat
    {
        return Stat::make('Total Value', $this->formatTotalValue($totalsByCurrency))
            ->description($this->totalValueDescription($totalsByCurrency, $highValueCarts))
            ->descriptionIcon(Heroicon::OutlinedCurrencyDollar)
            ->color('info');
    }

    /**
     * @param  list<array{currency: ?string, total: int}>  $totalsByCurrency
     */
    private function formatTotalValue(array $totalsByCurrency): string
    {
        $dominant = $totalsByCurrency[0] ?? null;

        if ($dominant === null) {
            return $this->formatMoney(0);
        }

        $formatted = CartMoney::formatMinor($dominant['total'], $dominant['currency']);
        $extraCurrencies = count($totalsByCurrency) - 1;

        if ($extraCurrencies > 0) {
            $formatted .= " (+{$extraCurrencies})";
        }

        return $formatted;
    }

    /**
     * @param  list<array{currency: ?string, total: int}>  $totalsByCurrency
     */
    private function totalValueDescription(array $totalsByCurrency, int $highValueCarts): string
    {
        $description = "{$highValueCarts} high-value carts";

        if (count($totalsByCurrency) > 1) {
            $breakdown = implode(' · ', array_map(
                static fn (array $row): string => CartMoney::formatMinor($row['total'], $row['currency']),
                $totalsByCurrency,
            ));

            $description .= " · {$breakdown}";
        }

        return $description;
    }

    private function formatMoney(int $amount): string
    {
        return CartMoney::formatMinor($amount);
    }
}
