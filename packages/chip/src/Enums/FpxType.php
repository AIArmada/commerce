<?php

declare(strict_types=1);

namespace AIArmada\Chip\Enums;

enum FpxType: string
{
    case B2C = 'fpx';

    case B2B1 = 'fpx_b2b1';

    public function label(): string
    {
        return match ($this) {
            self::B2C => 'FPX B2C (Standard FPX)',
            self::B2B1 => 'FPX B2B1 (Business/Corporate Account)',
        };
    }
}
