<?php

declare(strict_types=1);

use AIArmada\Cart\Runtime\Conditions\Pipeline\Resolvers\ItemsScopeResolver;
use Brick\Math\Exception\IntegerOverflowException;

function sumTotalsViaReflection(array $totals): int
{
    $method = new ReflectionMethod(ItemsScopeResolver::class, 'sumTotals');
    $method->setAccessible(true);

    return $method->invoke(new ItemsScopeResolver, $totals);
}

function calculateNextAmountViaReflection(int $currentAmount, int $after, int $before): mixed
{
    $method = new ReflectionMethod(ItemsScopeResolver::class, 'calculateNextAmount');
    $method->setAccessible(true);

    return $method->invoke(new ItemsScopeResolver, $currentAmount, $after, $before);
}

it('sums ordinary item totals', function (): void {
    expect(sumTotalsViaReflection([5, 7, -2]))->toBe(10);
});

it('routes overflowing totals through exact arithmetic instead of float', function (): void {
    sumTotalsViaReflection([PHP_INT_MAX, 1]);
})->throws(IntegerOverflowException::class);

it('detects positive and negative overflow in item phase deltas', function (): void {
    expect(calculateNextAmountViaReflection(PHP_INT_MAX, 1, 0))->toBeFloat()
        ->and(calculateNextAmountViaReflection(PHP_INT_MIN, 0, 1))->toBeFloat();
});
