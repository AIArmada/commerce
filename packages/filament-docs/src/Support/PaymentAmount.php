<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Support;

use Illuminate\Validation\ValidationException;

final class PaymentAmount
{
    public static function parse(mixed $value): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            $digits = ltrim($value, '0');
            $maximum = (string) PHP_INT_MAX;

            if ($digits !== '' && (strlen($digits) < strlen($maximum)
                || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) <= 0))) {
                return (int) $digits;
            }
        }

        throw ValidationException::withMessages([
            'amount_minor' => __('Payment amount must be a positive integer within the supported range.'),
        ]);
    }
}
