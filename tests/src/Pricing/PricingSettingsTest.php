<?php

declare(strict_types=1);

use AIArmada\Pricing\Settings\PricingSettings;
use AIArmada\Pricing\Settings\PromotionalPricingSettings;

describe('PricingSettings', function (): void {
    describe('class structure', function (): void {
        it('has expected public properties defined', function (): void {
            $reflection = new ReflectionClass(PricingSettings::class);
            $properties = array_map(fn ($p) => $p->getName(), $reflection->getProperties(ReflectionProperty::IS_PUBLIC));

            expect($properties)->toContain('defaultCurrency')
                ->and($properties)->toContain('decimalPlaces')
                ->and($properties)->toContain('pricesIncludeTax')
                ->and($properties)->toContain('roundingMode')
                ->and($properties)->toContain('minimumOrderValue')
                ->and($properties)->toContain('maximumOrderValue')
                ->and($properties)->toContain('promotionalPricingEnabled')
                ->and($properties)->toContain('tieredPricingEnabled')
                ->and($properties)->toContain('customerGroupPricingEnabled');
        });
    });

    describe('getCurrencySymbol static mapping', function (): void {
        it('has correct currency symbol mappings', function (): void {
            $reflection = new ReflectionClass(PricingSettings::class);
            $method = $reflection->getMethod('getCurrencySymbol');

            $instance = $reflection->newInstanceWithoutConstructor();
            $defaultCurrencyProp = $reflection->getProperty('defaultCurrency');

            $defaultCurrencyProp->setValue($instance, 'MYR');
            expect($method->invoke($instance))->toBe('RM');

            $defaultCurrencyProp->setValue($instance, 'USD');
            expect($method->invoke($instance))->toBe('$');

            $defaultCurrencyProp->setValue($instance, 'EUR');
            expect($method->invoke($instance))->toBe('€');

            $defaultCurrencyProp->setValue($instance, 'GBP');
            expect($method->invoke($instance))->toBe('£');

            $defaultCurrencyProp->setValue($instance, 'SGD');
            expect($method->invoke($instance))->toBe('S$');

            $defaultCurrencyProp->setValue($instance, 'AUD');
            expect($method->invoke($instance))->toBe('A$');

            $defaultCurrencyProp->setValue($instance, 'CAD');
            expect($method->invoke($instance))->toBe('C$');

            $defaultCurrencyProp->setValue($instance, 'THB');
            expect($method->invoke($instance))->toBe('฿');
        });
    });

    describe('formatAmount via reflection', function (): void {
        it('formats amount correctly', function (): void {
            $reflection = new ReflectionClass(PricingSettings::class);
            $method = $reflection->getMethod('formatAmount');

            $instance = $reflection->newInstanceWithoutConstructor();

            $defaultCurrencyProp = $reflection->getProperty('defaultCurrency');
            $defaultCurrencyProp->setValue($instance, 'MYR');

            $decimalPlacesProp = $reflection->getProperty('decimalPlaces');
            $decimalPlacesProp->setValue($instance, 2);

            expect($method->invoke($instance, 10000))->toBe('RM100.00');
            expect($method->invoke($instance, 9999))->toBe('RM99.99');
            expect($method->invoke($instance, 1))->toBe('RM0.01');
            expect($method->invoke($instance, 0))->toBe('RM0.00');
        });

        it('handles large amounts', function (): void {
            $reflection = new ReflectionClass(PricingSettings::class);
            $method = $reflection->getMethod('formatAmount');

            $instance = $reflection->newInstanceWithoutConstructor();

            $defaultCurrencyProp = $reflection->getProperty('defaultCurrency');
            $defaultCurrencyProp->setValue($instance, 'MYR');

            $decimalPlacesProp = $reflection->getProperty('decimalPlaces');
            $decimalPlacesProp->setValue($instance, 2);

            expect($method->invoke($instance, 100000000))->toBe('RM1,000,000.00');
        });

        it('handles zero decimal currencies', function (): void {
            $reflection = new ReflectionClass(PricingSettings::class);
            $method = $reflection->getMethod('formatAmount');

            $instance = $reflection->newInstanceWithoutConstructor();

            $defaultCurrencyProp = $reflection->getProperty('defaultCurrency');
            $defaultCurrencyProp->setValue($instance, 'JPY');

            $decimalPlacesProp = $reflection->getProperty('decimalPlaces');
            $decimalPlacesProp->setValue($instance, 0);

            expect($method->invoke($instance, 100))->toBe('¥100');
        });

        it('preserves configured decimal precision when it differs from the currency default', function (): void {
            $reflection = new ReflectionClass(PricingSettings::class);
            $method = $reflection->getMethod('formatAmount');

            $instance = $reflection->newInstanceWithoutConstructor();

            $defaultCurrencyProp = $reflection->getProperty('defaultCurrency');
            $defaultCurrencyProp->setValue($instance, 'USD');

            $decimalPlacesProp = $reflection->getProperty('decimalPlaces');
            $decimalPlacesProp->setValue($instance, 4);

            expect($method->invoke($instance, 1234))->toBe('$0.1234');
        });
    });
});

describe('PromotionalPricingSettings', function (): void {
    describe('class structure', function (): void {
        it('has expected public properties defined', function (): void {
            $reflection = new ReflectionClass(PromotionalPricingSettings::class);
            $properties = array_map(fn ($p) => $p->getName(), $reflection->getProperties(ReflectionProperty::IS_PUBLIC));

            expect($properties)->toContain('flashSalesEnabled')
                ->and($properties)->toContain('defaultFlashSaleDurationHours')
                ->and($properties)->toContain('maxDiscountPercentage')
                ->and($properties)->toContain('allowPromotionStacking')
                ->and($properties)->toContain('maxStackablePromotions')
                ->and($properties)->toContain('showOriginalPrice')
                ->and($properties)->toContain('showCountdownTimers');
        });
    });
});
