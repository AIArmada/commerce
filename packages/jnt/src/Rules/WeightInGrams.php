<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class WeightInGrams implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_numeric($value)) {
            $fail('The :attribute must be a number.');

            return;
        }

        $weight = (int) $value;

        if ($weight < 1 || $weight > 999999) {
            $fail('The :attribute must be between 1 and 999,999 grams');
        }
    }
}
