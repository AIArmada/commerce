<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Concerns;

use Illuminate\Support\Facades\Date;

trait ParsesPostgresTimestamps
{
    private const OFFSET_OR_FRACTIONAL_SUFFIX =
        '/(?:\.\d+|Z|[+-]\d{2}(?::?\d{2})?)\z/';

    protected function asDateTime($value)
    {
        if (
            is_string($value)
            && preg_match(self::OFFSET_OR_FRACTIONAL_SUFFIX, $value) === 1
        ) {
            return parent::asDateTime(Date::parse($value));
        }

        return parent::asDateTime($value);
    }
}
