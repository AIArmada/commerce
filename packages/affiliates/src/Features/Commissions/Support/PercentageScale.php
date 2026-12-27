<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Support;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

final class PercentageScale
{
    public static function percentScale(): int
    {
        return max(1, (int) config('affiliates.currency.percentage_scale', 100));
    }

    public static function divisor(): int
    {
        return self::percentScale() * 100;
    }

    public static function maxRate(): int
    {
        return self::divisor();
    }

    public static function apply(int $value, int $amountMinor): int
    {
        return self::applyBigInteger($value, BigInteger::of($amountMinor))->toInt();
    }

    public static function applyBigInteger(int $value, BigInteger $amount): BigInteger
    {
        return $amount->multipliedBy($value)->dividedBy(self::divisor(), RoundingMode::HalfUp);
    }
}
