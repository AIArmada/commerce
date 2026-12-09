<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use AIArmada\CommerceSupport\Contracts\ExchangeRateProvider;
use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use DateTimeInterface;
use Throwable;

final class SettingsExchangeRateProvider implements ExchangeRateProvider
{
    public function baseCurrency(): string
    {
        try {
            return mb_strtoupper(app(ExchangeRateSettings::class)->base);
        } catch (Throwable) {
            return (new ConfigExchangeRateProvider)->baseCurrency();
        }
    }

    public function rate(string $from, string $to, ?DateTimeInterface $asOf = null): ?float
    {
        try {
            $settings = app(ExchangeRateSettings::class);

            return ExchangeRateResolver::rate(
                $settings->base,
                $settings->rates,
                $settings->history,
                $from,
                $to,
                $asOf,
            );
        } catch (Throwable) {
            return (new ConfigExchangeRateProvider)->rate($from, $to, $asOf);
        }
    }
}
