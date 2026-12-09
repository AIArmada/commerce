<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Settings;

use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Spatie\LaravelSettings\Settings;

class PricingSettings extends Settings
{
    public string $defaultCurrency;

    public int $decimalPlaces;

    public bool $pricesIncludeTax;

    public string $roundingMode;

    public int $minimumOrderValue;

    public int $maximumOrderValue;

    public bool $promotionalPricingEnabled;

    public bool $tieredPricingEnabled;

    public bool $customerGroupPricingEnabled;

    public static function group(): string
    {
        return 'pricing';
    }

    public function getCurrencySymbol(): string
    {
        return MoneyFormatter::symbol($this->defaultCurrency);
    }

    public function formatAmount(int $amountInMinorUnits): string
    {
        $precision = max(0, $this->decimalPlaces);

        return MoneyFormatter::formatMinorWithScale(
            $amountInMinorUnits,
            $precision,
            $this->defaultCurrency,
            $precision,
        );
    }
}
