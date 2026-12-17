<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\ExchangeRateProvider;
use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use AIArmada\CommerceSupport\Support\CurrencyConverter;
use Illuminate\Support\Facades\Artisan;

function currencyConverter(array $rates = [], string $base = 'USD', array $history = []): CurrencyConverter
{
    $settings = new ExchangeRateSettings([
        'base' => $base,
        'rates' => $rates,
        'history' => $history,
    ]);
    $settings->save();

    return app(CurrencyConverter::class);
}

describe('CurrencyConverter', function (): void {
    beforeEach(function (): void {
        Artisan::call('settings:clear-cache');
    });

    it('converts minor units bidirectionally and rejects missing rates', function (): void {
        $converter = currencyConverter(['MYR' => 4.7]);

        expect($converter->convertMinor(10000, 'USD', 'MYR'))->toBe(47000)
            ->and($converter->convertMinor(47000, 'MYR', 'USD'))->toBe(10000)
            ->and($converter->convertMinor(10000, 'USD', 'JPY'))->toBeNull()
            ->and($converter->convertMinor(10000, 'JPY', 'USD'))->toBeNull();
    });

    it('returns the amount unchanged for the same currency', function (): void {
        expect(currencyConverter()->convertMinor(12345, 'MYR', 'myr'))->toBe(12345);
    });

    it('totals mixed currencies into base or target currencies without partial totals', function (): void {
        $converter = currencyConverter(['MYR' => 4.0, 'EUR' => 2.0]);

        expect($converter->totalMinor(['USD' => 100, 'MYR' => 400]))->toBe(200)
            ->and($converter->totalMinor(['USD' => 100, 'MYR' => 400], 'EUR'))->toBe(400)
            ->and($converter->totalMinor(['USD' => 100, 'JPY' => 5000]))->toBeNull();
    });

    it('converts with the rate effective at asOf', function (): void {
        $converter = currencyConverter(['MYR' => 4.7], 'USD', ['2026-01-01' => ['MYR' => 4.0]]);
        $asOf = new DateTimeImmutable('2026-03-01');

        expect($converter->convertMinor(400, 'MYR', 'USD', $asOf))->toBe(100)
            ->and($converter->totalMinor(['MYR' => 400], 'USD', $asOf))->toBe(100);
    });
});

it('converts different minor unit precisions and preserves exact identity', function (): void {
    $converter = currencyConverter(['JPY' => 150.0, 'KWD' => 0.3]);

    expect($converter->convertMinor(100, 'USD', 'JPY'))->toBe(150)
        ->and($converter->convertMinor(150, 'JPY', 'USD'))->toBe(100)
        ->and($converter->convertMinor(100, 'USD', 'KWD'))->toBe(300)
        ->and($converter->convertMinor(300, 'KWD', 'USD'))->toBe(100)
        ->and($converter->convertMinor(-150, 'JPY', 'KWD'))->toBe(-300)
        ->and($converter->convertMinor(PHP_INT_MIN, 'USD', 'usd'))->toBe(PHP_INT_MIN)
        ->and($converter->convertMinor(PHP_INT_MAX, 'USD', 'usd'))->toBe(PHP_INT_MAX)
        ->and($converter->convertMinor(PHP_INT_MAX, 'USD', 'JPY'))->toBeNull()
        ->and($converter->totalMinor(['USD' => PHP_INT_MAX, 'JPY' => 150], 'USD'))->toBeNull();
});

it('returns no invented disclosure for missing or identity rates and no dates for custom providers', function (): void {
    $converter = currencyConverter(['MYR' => 4.0]);

    expect($converter->convertMinorResult(100, 'USD', 'USD'))->toBe(['amount_minor' => 100, 'failure' => null, 'conversion' => null])
        ->and($converter->convertMinorResult(100, 'USD', 'JPY'))->toBe(['amount_minor' => null, 'failure' => 'rate_unavailable', 'conversion' => null])
        ->and($converter->totalMinorResult(['USD' => 100, 'JPY' => 100]))->toBe(['amount_minor' => null, 'failure' => 'rate_unavailable', 'conversion' => null])
        ->and($converter->convertMinorResult(100, 'USD', 'MYR')['conversion'])->toBe([
            'currency' => 'MYR', 'as_of' => null, 'source' => 'SettingsExchangeRateProvider', 'rate_dates' => ['MYR' => null],
        ]);

    $custom = new CurrencyConverter(new class implements ExchangeRateProvider
    {
        public function baseCurrency(): string
        {
            return 'USD';
        }

        public function rate(string $from, string $to, ?DateTimeInterface $asOf = null): ?float
        {
            return 4.0;
        }
    });

    expect($custom->convertMinorResult(100, 'USD', 'MYR'))->toBe([
        'amount_minor' => 400,
        'failure' => null,
        'conversion' => ['currency' => 'MYR', 'as_of' => null, 'source' => null, 'rate_dates' => null],
    ]);
});
