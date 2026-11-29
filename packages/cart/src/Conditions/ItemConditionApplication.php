<?php

declare(strict_types=1);

namespace AIArmada\Cart\Conditions;

final class ItemConditionApplication
{
    public static function perUnit(CartCondition $condition, int $subtotal, int $quantity): int
    {
        $unit = intdiv($subtotal, $quantity);
        $remainder = $subtotal % $quantity;

        return $condition->apply($unit) * ($quantity - $remainder)
            + ($remainder > 0 ? $condition->apply($unit + 1) * $remainder : 0);
    }
}
