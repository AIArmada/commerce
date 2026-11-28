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
