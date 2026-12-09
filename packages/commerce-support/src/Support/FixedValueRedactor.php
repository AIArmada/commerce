<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use OwenIt\Auditing\Contracts\AttributeRedactor;

final class FixedValueRedactor implements AttributeRedactor
{
    public static function redact(mixed $value): string
    {
        return '[REDACTED]';
    }
}
