<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use AIArmada\CommerceSupport\Support\CurrencyConverter;
use AIArmada\CommerceSupport\Support\SettingsExchangeRateProvider;
use Illuminate\Support\Facades\Artisan;

function seedExchangeRateSettings(string $base, array $rates, array $history = []): void
{
    $settings = new ExchangeRateSettings([
        'base' => $base,
        'rates' => $rates,
        'history' => $history,
    ]);
    $settings->save();
}

describe('SettingsExchangeRateProvider', function (): void {
    beforeEach(function (): void {
        Artisan::call('settings:clear-cache');
    });

    it('ships migration defaults through the normal migrate flow', function (): void {
        $settings = app(ExchangeRateSettings::class);

        expect($settings->base)->toBe('USD')
            ->and($settings->rates)->toBe([])
            ->and($settings->history)->toBe([]);
    });

    it('falls back to config when settings cannot load', function (): void {
        config(['commerce-support.currency.exchange_rates' => [
            'base' => 'USD',
            'rates' => ['MYR' => 4.7],
            'history' => [],
        ]]);

        $unloadable = (new ReflectionClass(ExchangeRateSettings::class))->newInstanceWithoutConstructor();
        app()->instance(ExchangeRateSettings::class, $unloadable);

        $provider = app(SettingsExchangeRateProvider::class);

        expect($provider->baseCurrency())->toBe('USD')
            ->and($provider->rate('USD', 'MYR'))->toBe(4.7);
    });

    it('prefers settings values once saved', function (): void {
        config(['commerce-support.currency.exchange_rates' => [
            'base' => 'USD',
            'rates' => ['MYR' => 4.7],
            'history' => [],
        ]]);
        seedExchangeRateSettings('USD', ['MYR' => 5.0]);

        $provider = app(SettingsExchangeRateProvider::class);

        expect($provider->rate('USD', 'MYR'))->toBe(5.0);
    });

    it('applies settings history for as-of conversion', function (): void {
        seedExchangeRateSettings('USD', ['MYR' => 6.0], ['2026-01-01' => ['MYR' => 4.0]]);

        $provider = app(SettingsExchangeRateProvider::class);

        expect($provider->rate('USD', 'MYR', new DateTimeImmutable('2026-03-01')))->toBe(4.0)
            ->and($provider->rate('USD', 'MYR'))->toBe(6.0);
    });
});

it('does not use current settings for missing historical legs', function (): void {
    seedExchangeRateSettings('USD', ['MYR' => 6.0, 'JPY' => 150.0], ['2026-01-01' => ['MYR' => 4.0]]);
    $provider = app(SettingsExchangeRateProvider::class);

    expect($provider->rate('USD', 'MYR', new DateTimeImmutable('2025-12-31')))->toBeNull()
        ->and($provider->rate('MYR', 'JPY', new DateTimeImmutable('2026-02-01')))->toBeNull()
        ->and($provider->rate('USD', 'MYR'))->toBe(6.0);
});

it('captures the actual fallback source and effective quote dates', function (): void {
    config(['commerce-support.currency.exchange_rates' => [
        'base' => 'USD',
        'rates' => ['MYR' => 6.0],
        'history' => ['2026-01-01' => ['MYR' => 4.0], '2026-02-01' => ['JPY' => 150.0]],
    ]]);

    $unloadable = (new ReflectionClass(ExchangeRateSettings::class))->newInstanceWithoutConstructor();
    app()->instance(ExchangeRateSettings::class, $unloadable);
    $converter = app(CurrencyConverter::class)->forReport();
    $date = new DateTimeImmutable('2026-03-01');

    config(['commerce-support.currency.exchange_rates.history' => []]);

    $result = $converter->convertMinorResult(400, 'MYR', 'JPY', $date);

    expect($result['amount_minor'])->toBe(150)
        ->and($result['conversion'])->toBe([
            'currency' => 'JPY',
            'as_of' => '2026-03-01',
            'source' => 'ConfigExchangeRateProvider',
            'rate_dates' => ['JPY' => '2026-02-01', 'MYR' => '2026-01-01'],
        ]);
});

it('binds direct conversion and total disclosure to the actual immutable fallback evidence', function (): void {
    config(['commerce-support.currency.exchange_rates' => [
        'base' => 'USD',
        'rates' => ['MYR' => 5.0],
        'history' => ['2026-01-01' => ['MYR' => 4.0]],
    ]]);
    $unloadable = (new ReflectionClass(ExchangeRateSettings::class))->newInstanceWithoutConstructor();
    app()->instance(ExchangeRateSettings::class, $unloadable);
    $converter = app(CurrencyConverter::class);
    $asOf = new DateTimeImmutable('2026-02-01');
    $current = $converter->convertMinorResult(100, 'USD', 'MYR');
    $historical = $converter->totalMinorResult(['USD' => 100, 'MYR' => 400], 'USD', $asOf);
    $snapshot = $converter->forReport();

    config(['commerce-support.currency.exchange_rates.rates' => ['MYR' => 6.0]]);
    config(['commerce-support.currency.exchange_rates.history' => ['2026-02-01' => ['MYR' => 2.0]]]);

    expect($current)->toBe([
        'amount_minor' => 500,
        'failure' => null,
        'conversion' => ['currency' => 'MYR', 'as_of' => null, 'source' => 'ConfigExchangeRateProvider', 'rate_dates' => ['MYR' => null]],
    ])->and($historical)->toBe([
        'amount_minor' => 200,
        'failure' => null,
        'conversion' => ['currency' => 'USD', 'as_of' => '2026-02-01', 'source' => 'ConfigExchangeRateProvider', 'rate_dates' => ['MYR' => '2026-01-01']],
    ])->and($snapshot->convertMinorResult(100, 'USD', 'MYR'))->toBe($current)
        ->and($snapshot->totalMinorResult(['USD' => 100, 'MYR' => 400], 'USD', $asOf))->toBe($historical)
        ->and($converter->convertMinorResult(100, 'USD', 'MYR')['amount_minor'])->toBe(600)
        ->and($converter->totalMinorResult(['USD' => 100, 'MYR' => 400], 'USD', $asOf)['conversion']['rate_dates'])->toBe(['MYR' => '2026-02-01']);
});
