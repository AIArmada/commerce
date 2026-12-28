<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use Brick\Math\Exception\IntegerOverflowException;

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

it('rejects oversized database minor-unit aggregates without truncation', function (): void {
    expect(MoneyNormalizer::checkedMinor('9223372036854775807'))->toBe(PHP_INT_MAX)
        ->and(MoneyNormalizer::checkedMinor('-9223372036854775808'))->toBe(PHP_INT_MIN)
        ->and(MoneyNormalizer::addMinor('9007199254740993', '-1'))->toBe(9007199254740992)
        ->and(MoneyNormalizer::sumMinor([PHP_INT_MAX, 1, -1]))->toBe(PHP_INT_MAX)
        ->and(MoneyNormalizer::subtractMinor(PHP_INT_MIN, -1))->toBe(PHP_INT_MIN + 1);
    expect(fn (): int => MoneyNormalizer::checkedMinor('9223372036854775808'))->toThrow(IntegerOverflowException::class);
    expect(fn (): int => MoneyNormalizer::addMinor(PHP_INT_MAX, 1))->toThrow(IntegerOverflowException::class);
});

it('rounds decimal money at the explicit currency precision', function (): void {
    expect(MoneyNormalizer::fromDecimal('12.5', 'JPY'))->toBe(13)
        ->and(MoneyNormalizer::fromDecimal('1.2345', 'KWD'))->toBe(1235)
        ->and(MoneyNormalizer::toDecimalString(1234, 'JPY'))->toBe('1234')
        ->and(MoneyNormalizer::toDecimalString(1234, 'KWD'))->toBe('1.234');
});
