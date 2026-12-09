<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Support;

use AIArmada\CommerceSupport\Support\MoneyFormatter;

final class MoneyHelper
{
    public static function centsToDisplay(?int $cents): ?string
    {
        if ($cents === null) {
            return null;
        }

        return self::integerToDecimal($cents);
    }

    public static function displayToCents(?string $display): ?int
    {
        if ($display === null || $display === '') {
            return null;
        }

        return self::decimalToInteger($display);
    }

    public static function basisPointsToDisplay(?int $basisPoints): ?string
    {
        if ($basisPoints === null) {
            return null;
        }

        return self::integerToDecimal($basisPoints);
    }

    public static function displayToBasisPoints(?string $display): ?int
    {
        if ($display === null || $display === '') {
            return null;
        }

        return self::decimalToInteger($display);
    }

    public static function formatMoney(int $cents, string $currency = 'MYR'): string
    {
        return MoneyFormatter::formatMinor($cents, $currency ?: self::defaultCurrency());
    }

    public static function formatPercentage(int $basisPoints): string
    {
        $percentage = $basisPoints / 100;

        return mb_rtrim(mb_rtrim(number_format($percentage, 2), '0'), '.') . '%';
    }

    public static function defaultCurrency(): string
    {
        return mb_strtoupper((string) config('filament-vouchers.default_currency', 'MYR'));
    }

    private static function integerToDecimal(int $value): string
    {
        $sign = $value < 0 ? '-' : '';
        $absolute = abs($value);

        return $sign . intdiv($absolute, 100) . '.' . mb_str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function decimalToInteger(string $value): ?int
    {
        $value = mb_trim($value);

        /** @var non-empty-string $pattern */
        $pattern = '/^([+-]?)(\d+)(?:\.(\d+))?$/';

        if (! preg_match($pattern, $value, $matches)) {
            return null;
        }

        $sign = ($matches[1] ?? '') === '-' ? -1 : 1;
        $whole = (int) $matches[2];
        $fraction = $matches[3] ?? '';
        $minor = (int) mb_str_pad(mb_substr($fraction, 0, 2), 2, '0');

        if (mb_strlen($fraction) > 2 && (int) mb_substr($fraction, 2, 1) >= 5) {
            $minor++;
        }

        if ($minor >= 100) {
            $whole++;
            $minor -= 100;
        }

        return $sign * (($whole * 100) + $minor);
    }
}
