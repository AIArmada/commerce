<?php

declare(strict_types=1);

namespace AIArmada\Chip\Support;

use AIArmada\Chip\Data\ProductData;
use AIArmada\Chip\Exceptions\ChipValidationException;
use InvalidArgumentException;

final class TaxPercent
{
    public static function normalize(mixed $value): float | int | string
    {
        if (is_string($value)) {
            $value = mb_trim($value);
        }

        if ((is_float($value) && ! is_finite($value))
            || ! is_numeric($value)
            || $value < 0
            || $value > 100) {
            throw new ChipValidationException('Product tax percent must be a number between 0 and 100.');
        }

        try {
            [$digits, $denominator] = ProductData::decimalParts($value, '');
        } catch (InvalidArgumentException) {
            throw new ChipValidationException('Product tax percent must have at most 5 digits with no more than 2 decimal places.');
        }

        if (mb_strlen(mb_ltrim($digits, '-')) > 5 || mb_strlen($denominator) - 1 > 2) {
            throw new ChipValidationException('Product tax percent must have at most 5 digits with no more than 2 decimal places.');
        }

        return $value;
    }
}
