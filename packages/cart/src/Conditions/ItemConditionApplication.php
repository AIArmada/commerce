<?php

declare(strict_types=1);

namespace AIArmada\Cart\Conditions;

final class ItemConditionApplication
{
    /**
     * Allocate remainder minor units to the earliest units. Disjoint ranges
     * partition the exact line subtotal without floating-point arithmetic.
     */
    public static function subtotalForQuantity(int $subtotal, int $totalQuantity, int $selectedQuantity, int $offset = 0): int
    {
        if ($totalQuantity <= 0 || $selectedQuantity <= 0 || $offset >= $totalQuantity) {
            return 0;
        }

        $offset = max(0, $offset);
        $selectedQuantity = min($selectedQuantity, $totalQuantity - $offset);
        $unit = intdiv($subtotal, $totalQuantity);
        $remainder = $subtotal % $totalQuantity;
        $extra = min($selectedQuantity, max(0, $remainder - $offset));

        return $unit * $selectedQuantity + $extra;
    }

    public static function perUnit(CartCondition $condition, int $subtotal, int $quantity): int
    {
        $unit = intdiv($subtotal, $quantity);
        $remainder = $subtotal % $quantity;

        return $condition->apply($unit) * ($quantity - $remainder)
            + ($remainder > 0 ? $condition->apply($unit + 1) * $remainder : 0);
    }
}
