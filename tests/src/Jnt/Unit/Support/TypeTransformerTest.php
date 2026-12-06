<?php

declare(strict_types=1);

use AIArmada\Jnt\Data\TypeTransformer;

describe('TypeTransformer - Generic Methods', function (): void {
    it('converts numeric inputs to truncated integer strings', function (): void {
        expect(TypeTransformer::toIntegerString(5))->toBe('5');
        expect(TypeTransformer::toIntegerString(999))->toBe('999');
        expect(TypeTransformer::toIntegerString(1))->toBe('1');
        expect(TypeTransformer::toIntegerString(5.7))->toBe('5');
        expect(TypeTransformer::toIntegerString(999.99))->toBe('999');
        expect(TypeTransformer::toIntegerString(1.1))->toBe('1');
        expect(TypeTransformer::toIntegerString('5'))->toBe('5');
        expect(TypeTransformer::toIntegerString('999'))->toBe('999');
        expect(TypeTransformer::toIntegerString('1'))->toBe('1');
    });

    it('formats numeric inputs with the requested decimal precision', function (): void {
        expect(TypeTransformer::toDecimalString(5))->toBe('5.00');
        expect(TypeTransformer::toDecimalString(999))->toBe('999.00');
        expect(TypeTransformer::toDecimalString(0))->toBe('0.00');
        expect(TypeTransformer::toDecimalString(5.5))->toBe('5.50');
        expect(TypeTransformer::toDecimalString(5.1))->toBe('5.10');
        expect(TypeTransformer::toDecimalString(5.456))->toBe('5.46');
        expect(TypeTransformer::toDecimalString(5.454))->toBe('5.45');
        expect(TypeTransformer::toDecimalString('5'))->toBe('5.00');
        expect(TypeTransformer::toDecimalString('5.5'))->toBe('5.50');
        expect(TypeTransformer::toDecimalString('5.456'))->toBe('5.46');
        expect(TypeTransformer::toDecimalString(5.456, 3))->toBe('5.456');
        expect(TypeTransformer::toDecimalString(5.4567, 3))->toBe('5.457');
        expect(TypeTransformer::toDecimalString(5, 4))->toBe('5.0000');
    });
});

describe('TypeTransformer - Context-Aware Methods', function (): void {
    describe('forItemWeight (GRAMS → integer)', function (): void {
        it('formats item weights as truncated integer grams', function (): void {
            expect(TypeTransformer::forItemWeight(500))->toBe('500');
            expect(TypeTransformer::forItemWeight(1000))->toBe('1000');
            expect(TypeTransformer::forItemWeight(1))->toBe('1');
            expect(TypeTransformer::forItemWeight(250))->toBe('250');
            expect(TypeTransformer::forItemWeight(500.7))->toBe('500');
            expect(TypeTransformer::forItemWeight(999.99))->toBe('999');
            expect(TypeTransformer::forItemWeight(500.5))->toBe('500');
            expect(TypeTransformer::forItemWeight('500'))->toBe('500');
            expect(TypeTransformer::forItemWeight('1000'))->toBe('1000');
            expect(TypeTransformer::forItemWeight('180'))->toBe('180');
        });
    });

    describe('forPackageWeight (KILOGRAMS → 2 decimals)', function (): void {
        it('formats package weights as two-decimal kilograms', function (): void {
            expect(TypeTransformer::forPackageWeight(5))->toBe('5.00');
            expect(TypeTransformer::forPackageWeight(10))->toBe('10.00');
            expect(TypeTransformer::forPackageWeight(1))->toBe('1.00');
            expect(TypeTransformer::forPackageWeight(5.5))->toBe('5.50');
            expect(TypeTransformer::forPackageWeight(5.1))->toBe('5.10');
            expect(TypeTransformer::forPackageWeight(5.456))->toBe('5.46');
            expect(TypeTransformer::forPackageWeight(0.01))->toBe('0.01');
            expect(TypeTransformer::forPackageWeight(999.99))->toBe('999.99');
            expect(TypeTransformer::forPackageWeight(2.5))->toBe('2.50');
            expect(TypeTransformer::forPackageWeight(15.456))->toBe('15.46');
            expect(TypeTransformer::forPackageWeight('5'))->toBe('5.00');
            expect(TypeTransformer::forPackageWeight('5.5'))->toBe('5.50');
            expect(TypeTransformer::forPackageWeight('5.456'))->toBe('5.46');
        });
    });

    describe('forDimension (CENTIMETERS → 2 decimals)', function (): void {
        it('formats dimensions as two-decimal centimeters', function (): void {
            expect(TypeTransformer::forDimension(25))->toBe('25.00');
            expect(TypeTransformer::forDimension(50))->toBe('50.00');
            expect(TypeTransformer::forDimension(1))->toBe('1.00');
            expect(TypeTransformer::forDimension(30))->toBe('30.00');
            expect(TypeTransformer::forDimension(20))->toBe('20.00');
            expect(TypeTransformer::forDimension(10))->toBe('10.00');
            expect(TypeTransformer::forDimension(25.5))->toBe('25.50');
            expect(TypeTransformer::forDimension(25.1))->toBe('25.10');
            expect(TypeTransformer::forDimension(25.756))->toBe('25.76');
            expect(TypeTransformer::forDimension(0.01))->toBe('0.01');
            expect(TypeTransformer::forDimension(999.99))->toBe('999.99');
            expect(TypeTransformer::forDimension(15.756))->toBe('15.76');
            expect(TypeTransformer::forDimension('25'))->toBe('25.00');
            expect(TypeTransformer::forDimension('25.5'))->toBe('25.50');
            expect(TypeTransformer::forDimension('25.756'))->toBe('25.76');
        });
    });

    describe('money conversion (MALAYSIAN RINGGIT)', function (): void {
        it('converts major API values to integer minor units', function (): void {
            expect(TypeTransformer::moneyToMinor(150))->toBe(15000);
            expect(TypeTransformer::moneyToMinor('19.90'))->toBe(1990);
            expect(TypeTransformer::moneyToMinor('0.01'))->toBe(1);
        });

        it('converts integer minor units to exact API strings', function (): void {
            expect(TypeTransformer::forMoney(15000))->toBe('150.00');
            expect(TypeTransformer::forMoney(1990))->toBe('19.90');
            expect(TypeTransformer::forMoney(1))->toBe('0.01');
            expect(TypeTransformer::forMoney(99999999))->toBe('999999.99');
            expect(TypeTransformer::forMoney(129999))->toBe('1299.99');
            expect(TypeTransformer::forMoney(50))->toBe('0.50');
        });

        it('rejects API money with more than two decimal places', function (): void {
            TypeTransformer::moneyToMinor('150.456');
        })->throws(InvalidArgumentException::class);

        it('round trips both integer boundaries without overflowing', function (): void {
            expect(TypeTransformer::moneyToMinor(TypeTransformer::forMoney(PHP_INT_MAX)))->toBe(PHP_INT_MAX)
                ->and(TypeTransformer::moneyToMinor(TypeTransformer::forMoney(PHP_INT_MIN)))->toBe(PHP_INT_MIN)
                ->and(TypeTransformer::moneyToMinor('000.01'))->toBe(1)
                ->and(TypeTransformer::moneyToMinor(-0.001))->toBe(0);
        });

        it('rejects out-of-range carrier money rather than overflowing', function (int | float | string $major): void {
            expect(fn () => TypeTransformer::moneyToMinor($major))->toThrow(InvalidArgumentException::class);
        })->with([PHP_INT_MAX, PHP_INT_MIN, (string) PHP_INT_MAX, (string) PHP_INT_MIN, 1e100, INF, NAN]);

        it('formats negative minor units without floating point math', function (): void {
            expect(TypeTransformer::forMoney(-1990))->toBe('-19.90');
        });
    });
});

describe('TypeTransformer - Boolean Methods', function (): void {
    it('normalizes boolean inputs to carrier Y or N', function (): void {
        expect(TypeTransformer::toBooleanString(true))->toBe('Y');
        expect(TypeTransformer::toBooleanString(false))->toBe('N');
        expect(TypeTransformer::toBooleanString('Y'))->toBe('Y');
        expect(TypeTransformer::toBooleanString('y'))->toBe('Y');
        expect(TypeTransformer::toBooleanString('N'))->toBe('N');
        expect(TypeTransformer::toBooleanString('n'))->toBe('N');
        expect(TypeTransformer::toBooleanString('X'))->toBe('N');
        expect(TypeTransformer::toBooleanString(''))->toBe('N');
        expect(TypeTransformer::toBooleanString('false'))->toBe('N');
    });

    it('normalizes carrier flags and boolean values', function (): void {
        expect(TypeTransformer::fromBooleanString('Y'))->toBeTrue();
        expect(TypeTransformer::fromBooleanString('y'))->toBeTrue();
        expect(TypeTransformer::fromBooleanString('N'))->toBeFalse();
        expect(TypeTransformer::fromBooleanString('n'))->toBeFalse();
        expect(TypeTransformer::fromBooleanString(true))->toBeTrue();
        expect(TypeTransformer::fromBooleanString(false))->toBeFalse();
    });
});
