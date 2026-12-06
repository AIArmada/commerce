<?php

declare(strict_types=1);

use AIArmada\Pricing\Settings\PricingSettings;
use AIArmada\Pricing\Settings\PromotionalPricingSettings;

it('uses the configured settings groups', function (): void {
    expect(PricingSettings::group())->toBe('pricing')
        ->and(PromotionalPricingSettings::group())->toBe('pricing_promotional');
});

it('maps configured currencies to their display symbols', function (): void {
    $reflection = new ReflectionClass(PricingSettings::class);
    $instance = $reflection->newInstanceWithoutConstructor();
    $currency = $reflection->getProperty('defaultCurrency');

    foreach (['MYR' => 'RM', 'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'SGD' => 'S$', 'AUD' => 'A$', 'CAD' => 'C$', 'THB' => '฿'] as $code => $symbol) {
        $currency->setValue($instance, $code);

        expect($instance->getCurrencySymbol())->toBe($symbol);
    }
});

it('formats minor units using the configured currency and precision', function (): void {
    $reflection = new ReflectionClass(PricingSettings::class);
    $instance = $reflection->newInstanceWithoutConstructor();
    $currency = $reflection->getProperty('defaultCurrency');
    $precision = $reflection->getProperty('decimalPlaces');

    $currency->setValue($instance, 'MYR');
    $precision->setValue($instance, 2);

    expect($instance->formatAmount(10000))->toBe('RM100.00')
        ->and($instance->formatAmount(9999))->toBe('RM99.99')
        ->and($instance->formatAmount(1))->toBe('RM0.01')
        ->and($instance->formatAmount(0))->toBe('RM0.00')
        ->and($instance->formatAmount(100000000))->toBe('RM1,000,000.00');

    $currency->setValue($instance, 'JPY');
    $precision->setValue($instance, 0);

    expect($instance->formatAmount(100))->toBe('¥100');

    $currency->setValue($instance, 'USD');
    $precision->setValue($instance, 4);

    expect($instance->formatAmount(1234))->toBe('$0.1234');
});
