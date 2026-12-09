<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Traits;

use AIArmada\CommerceSupport\Support\MoneyFormatter;

trait FormatsMoney
{
    /**
     * Format an amount in minor units as a currency string using Akaunting Money.
     *
     * @param  int  $amountInMinorUnits  The amount in minor units (cents, sen, etc.)
     * @param  string|null  $currency  Optional currency override (uses model's currency property if null)
     * @return string Formatted money string (e.g., "RM100.00", "$5.00", "¥10,000")
     */
    protected function formatMoney(int $amountInMinorUnits, ?string $currency = null): string
    {
        return MoneyFormatter::formatMinor($amountInMinorUnits, $currency ?? $this->currency ?? $this->getDefaultCurrency());
    }

    protected function getDefaultCurrency(): string
    {
        return (string) config('commerce-support.currency.default', 'MYR');
    }
}
