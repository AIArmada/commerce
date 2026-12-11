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

it('sums ordinary item totals', function (): void {
    expect(sumTotalsViaReflection([5, 7, -2]))->toBe(10);
});

it('routes overflowing totals through exact arithmetic instead of float', function (): void {
    sumTotalsViaReflection([PHP_INT_MAX, 1]);
})->throws(IntegerOverflowException::class);
