<?php

declare(strict_types=1);

use AIArmada\Products\Support\MeasurementNormalizer;
use AIArmada\Products\Support\ProductShipping;

it('normalizes valid numeric measurements and retains missing measurements', function (): void {
    expect(MeasurementNormalizer::weightToGrams('2.5', 'kg'))->toBe(2500)
        ->and(MeasurementNormalizer::dimensionToCentimetres('2.5', 'm'))->toBe(250.0)
        ->and(MeasurementNormalizer::weightToGrams(null, 'kg'))->toBeNull()
        ->and(MeasurementNormalizer::dimensionToCentimetres('', 'cm'))->toBeNull()
        ->and(ProductShipping::weightGrams(0, 'g'))->toBeNull();
});

it('rejects invalid and overflowing shipping measurements', function (float | int | string $value): void {
    expect(fn () => ProductShipping::weightGrams($value, 'kg'))->toThrow(InvalidArgumentException::class);
    expect(fn () => ProductShipping::dimensionsCm($value, 1, 1, 'm'))->toThrow(InvalidArgumentException::class);
})->with([
    'non-numeric' => 'invalid',
    'negative' => -1,
    'infinite' => INF,
    'not a number' => NAN,
    'overflow' => PHP_INT_MAX,
    'numeric overflow' => '1e100',
]);

it('aggregates only measured shippable components', function (): void {
    expect(ProductShipping::compositeWeightGrams([
        ['requires_shipping' => true, 'weight' => 1250, 'quantity' => 2],
        ['requires_shipping' => true, 'weight' => 250, 'quantity' => 3],
        ['requires_shipping' => false, 'weight' => 1000, 'quantity' => 5],
        ['requires_shipping' => true, 'weight' => null, 'quantity' => 1],
    ]))->toBe(3250)
        ->and(ProductShipping::compositeWeightGrams([]))->toBeNull()
        ->and(ProductShipping::compositeWeightGrams([
            ['requires_shipping' => true, 'weight' => PHP_INT_MAX, 'quantity' => 1],
        ]))->toBe(PHP_INT_MAX);
});

it('rejects composite shipping weight multiplication and addition overflow', function (): void {
    expect(fn () => ProductShipping::compositeWeightGrams([
        ['requires_shipping' => true, 'weight' => PHP_INT_MAX, 'quantity' => 2],
    ]))->toThrow(InvalidArgumentException::class);

    expect(fn () => ProductShipping::compositeWeightGrams([
        ['requires_shipping' => true, 'weight' => PHP_INT_MAX, 'quantity' => 1],
        ['requires_shipping' => true, 'weight' => 1, 'quantity' => 1],
    ]))->toThrow(InvalidArgumentException::class);
});
