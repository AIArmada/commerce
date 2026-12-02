<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\MoneyNormalizer;

it('normalizes decimal money without binary floating point multiplication', function (): void {
    expect(MoneyNormalizer::fromDecimal('1.005'))->toBe(101)
        ->and(MoneyNormalizer::fromDecimal('90071992547409.93'))->toBe(9007199254740993)
        ->and(MoneyNormalizer::toDecimalString(9007199254740993))->toBe('90071992547409.93')
        ->and(MoneyNormalizer::toDecimalString(PHP_INT_MIN))->toBe('-92233720368547758.08')
        ->and(MoneyNormalizer::toDecimalString(-1))->toBe('-0.01')
        ->and(MoneyNormalizer::toDecimalString(0))->toBe('0.00')
        ->and(MoneyNormalizer::adjustPercentage(100, '14.5', true))->toBe(115)
        ->and(MoneyNormalizer::adjustPercentage(50, '29', false))->toBe(36);
});
