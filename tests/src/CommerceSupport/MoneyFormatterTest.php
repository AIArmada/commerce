<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Brick\Math\Exception\IntegerOverflowException;

describe('MoneyFormatter minor-unit APIs', function (): void {
    it('formats currency symbols and case-insensitive currency codes', function (): void {
        expect(MoneyFormatter::symbol('usd'))->toBe('$');
        expect(MoneyFormatter::symbol('sgd'))->toBe('S$');
        expect(MoneyFormatter::symbol('aud'))->toBe('A$');
        expect(MoneyFormatter::symbol('cad'))->toBe('C$');
        expect(MoneyFormatter::symbol('zzz'))->toBe('ZZZ ');
        expect(MoneyFormatter::formatMinor(12345, 'USD'))->toBe('$123.45');
        expect(MoneyFormatter::formatMinor(12345, 'SGD'))->toBe('S$123.45');
        expect(MoneyFormatter::formatMinor(12345, 'AUD'))->toBe('A$123.45');
        expect(MoneyFormatter::formatMinor(12345, 'CAD'))->toBe('C$123.45');
        expect(MoneyFormatter::formatMinorWithCode(12345, 'usd'))->toBe('123.45 USD');
        expect(MoneyFormatter::precisionFor('JPY'))->toBe(0);
        expect(MoneyFormatter::formatMinor(12345, 'JPY'))->toBe('¥12,345');
    });

    it('formats golden minor-unit values using currency precision', function (): void {
        expect(MoneyFormatter::formatMinor(1234, 'EUR'))->toBe('€12.34')
            ->and(MoneyFormatter::formatMinorWithCode(1234, 'USD'))->toBe('12.34 USD')
            ->and(MoneyFormatter::decimalFromMinor(1234, 'KWD'))->toBe('1.234')
            ->and(MoneyFormatter::formatMinor(1234, 'JPY'))->toBe('¥1,234')
            ->and(MoneyFormatter::formatMinor(-1234, 'USD'))->toBe('-$12.34');
    });

    it('accepts only integer minor units', function (): void {
        expect(fn (): string => MoneyFormatter::formatMinor(12.5, 'USD'))
            ->toThrow(TypeError::class);
        expect(fn (): string => MoneyFormatter::formatMinorWithCode('12', 'USD'))
            ->toThrow(TypeError::class);
        expect(fn (): string => MoneyFormatter::decimalFromMinor('12', 'USD'))
            ->toThrow(TypeError::class);
    });
});

describe('MoneyFormatter major-unit APIs', function (): void {
    it('formats integer major-unit values without decimal coercion', function (): void {
        expect(MoneyFormatter::formatMajor(19, 'MYR'))->toBe('RM19.00')
            ->and(MoneyFormatter::formatMajorWithCode(19, 'MYR'))->toBe('19.00 MYR')
            ->and(MoneyFormatter::decimalFromMajor(19, 'USD'))->toBe('19.00')
            ->and(MoneyFormatter::majorToMinor(19, 'MYR'))->toBe(1900)
            ->and(MoneyFormatter::majorToMinor(19, 'JPY'))->toBe(19)
            ->and(MoneyFormatter::formatMajor(19, 'KWD'))->toBe('د.ك19.000');
    });

    it('rejects decimal major-unit input instead of rounding implicitly', function (): void {
        expect(fn (): string => MoneyFormatter::formatMajor(19.99, 'USD'))
            ->toThrow(TypeError::class);
        expect(fn (): int => MoneyFormatter::majorToMinor('19', 'USD'))
            ->toThrow(TypeError::class);
        expect(fn (): string => MoneyFormatter::decimalFromMajor(19.99, 'USD'))
            ->toThrow(TypeError::class);
    });

    it('formats large minor-unit values without float drift', function (): void {
        expect(MoneyFormatter::decimalFromMinor(123456789012345678, 'USD'))->toBe('1,234,567,890,123,456.78')
            ->and(MoneyFormatter::formatMinorWithCode(123456789012345678, 'USD'))->toBe('1,234,567,890,123,456.78 USD');
    });

    it('rounds half away from zero when display precision is lower', function (): void {
        expect(MoneyFormatter::decimalFromMinor(1999, 'USD', 0))->toBe('20')
            ->and(MoneyFormatter::decimalFromMinor(1234, 'USD', 0))->toBe('12')
            ->and(MoneyFormatter::decimalFromMinor(1250, 'USD', 1))->toBe('12.5')
            ->and(MoneyFormatter::decimalFromMinor(-1999, 'USD', 0))->toBe('-20');
    });
});

it('formats signed integer boundaries without floating point arithmetic', function (): void {
    expect(MoneyFormatter::decimalFromMinor(PHP_INT_MIN, 'USD'))->toBe('-92,233,720,368,547,758.08')
        ->and(MoneyFormatter::decimalFromMinor(PHP_INT_MAX, 'USD', 3))->toBe('92,233,720,368,547,758.070')
        ->and(MoneyFormatter::decimalFromMinor(PHP_INT_MAX, 'USD', 0))->toBe('92,233,720,368,547,758')
        ->and(MoneyFormatter::decimalFromMajor(PHP_INT_MAX, 'USD'))->toBe('9,223,372,036,854,775,807.00')
        ->and(MoneyFormatter::formatMajor(-1, 'USD', 3))->toBe('-$1.000');
    expect(fn (): int => MoneyFormatter::majorToMinor(PHP_INT_MAX, 'USD'))->toThrow(IntegerOverflowException::class);
});

it('does not render a negative sign when the scaled amount is zero', function (): void {
    expect(MoneyFormatter::decimalFromMinor(-1, 'USD', 0))->toBe('0')
        ->and(MoneyFormatter::formatMinor(-49, 'USD', 0))->toBe('$0')
        ->and(MoneyFormatter::formatMinor(-50, 'USD', 0))->toBe('-$1');
});
