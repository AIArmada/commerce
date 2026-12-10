<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Concerns;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentCashierChip\CustomerPortal\Pages\BillingDashboard;

trait InteractsWithCashierChipData
{
    protected static function hasWidgetOwnerContext(): bool
    {
        return BillingDashboard::canAccess();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function rememberWidgetValue(string $key, callable $callback): mixed
    {
        return OwnerCache::remember(
            OwnerContext::resolve(),
            'filament-cashier-chip.widget.' . $key,
            (int) config('filament-cashier-chip.widgets.cache_ttl', 120),
            $callback,
        );
    }

    protected function formatCurrency(int $amount): string
    {
        $currency = config('cashier-chip.currency', 'MYR');
        $precision = (int) config('filament-cashier-chip.tables.amount_precision', 2);

        return mb_strtoupper($currency) . ' ' . MoneyFormatter::decimalFromMinor($amount, $currency, $precision);
    }

    protected function currency(): string
    {
        return config('cashier-chip.currency', 'MYR');
    }

    protected function safeCurrencyCode(): string
    {
        $currency = mb_strtoupper((string) $this->currency());

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'MYR';
    }
}
