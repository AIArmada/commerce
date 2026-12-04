<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Support;

final class PurchaseRevenueExpressions
{
    /**
     * SQL expression evaluating to the purchase total in minor units.
     *
     * @return literal-string
     */
    public static function totalMinor(): string
    {
        return "COALESCE(CASE WHEN (purchase->>'total') ~ '^-?[0-9]+$' THEN (purchase->>'total')::bigint ELSE 0 END, 0)";
    }

    /**
     * SQL expression evaluating to the raw payment-method key.
     *
     * @return literal-string
     */
    public static function paymentMethodKey(): string
    {
        return "COALESCE(payment->>'payment_type', transaction_data->>'payment_method', 'unknown')";
    }
}
