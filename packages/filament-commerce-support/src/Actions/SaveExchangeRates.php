<?php

declare(strict_types=1);

namespace AIArmada\FilamentCommerceSupport\Actions;

use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use DomainException;

final readonly class SaveExchangeRates
{
    /**
     * @param  array<string, float>  $rates
     */
    public function execute(ExchangeRateSettings $settings, string $base, array $rates): void
    {
        if ($settings->history !== [] && mb_strtoupper($settings->base) !== mb_strtoupper($base)) {
            throw new DomainException('The base currency cannot change while historical exchange rate snapshots exist.');
        }

        $settings->base = $base;
        $settings->rates = $rates;
        $settings->save();
    }
}
