<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use AIArmada\CommerceSupport\Contracts\ExchangeRateProvider;
use DateTimeInterface;

final class ConfigExchangeRateProvider implements ExchangeRateProvider
{
    public function baseCurrency(): string
    {
        return mb_strtoupper((string) config('commerce-support.currency.exchange_rates.base', 'USD'));
    }

    public function rate(string $from, string $to, ?DateTimeInterface $asOf = null): ?float
    {
        /** @var array<string, mixed> $rates */
        $rates = config('commerce-support.currency.exchange_rates.rates', []);

        /** @var array<string, mixed> $history */
        $history = config('commerce-support.currency.exchange_rates.history', []);

        return ExchangeRateResolver::rate($this->baseCurrency(), $rates, $history, $from, $to, $asOf);
    }
}
