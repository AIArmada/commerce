<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use AIArmada\CommerceSupport\Support\MoneyFormatter;

final class BillingCurrency
{
    public static function normalize(string $currency): string
    {
        return mb_strtoupper(mb_trim($currency));
    }

    /** @param array<string, float|int> $rates */
    public static function convert(int $amount, string $source, string $target, array $rates): int
    {
        $source = self::normalize($source);
        $target = self::normalize($target);

        if ($source === $target) {
            return $amount;
        }

        $normalizedRates = [];

        foreach ($rates as $currency => $rate) {
            $normalizedRates[self::normalize((string) $currency)] = $rate;
        }

        $sourceRate = $normalizedRates[$source] ?? null;
        $targetRate = $normalizedRates[$target] ?? null;

        if (! is_numeric($sourceRate) || ! is_numeric($targetRate) || $sourceRate <= 0 || $targetRate <= 0) {
            return 0;
        }

        $scale = 10 ** (MoneyFormatter::precisionFor($target) - MoneyFormatter::precisionFor($source));

        return (int) round($amount * $targetRate / $sourceRate * $scale);
    }

    /** @param array<string, int> $amounts
     * @param  array<string, float|int>  $rates
     */
    public static function total(array $amounts, string $base, bool $convert, array $rates): int
    {
        $base = self::normalize($base);
        $normalized = [];

        foreach ($amounts as $currency => $amount) {
            $currency = self::normalize((string) $currency);
            $normalized[$currency] = ($normalized[$currency] ?? 0) + $amount;
        }

        $total = $normalized[$base] ?? 0;

        if ($convert) {
            foreach ($normalized as $currency => $amount) {
                if ($currency !== $base) {
                    $total += self::convert($amount, $currency, $base, $rates);
                }
            }
        }

        return $total;
    }

    public static function major(int $amount, string $currency): float
    {
        return $amount / (10 ** MoneyFormatter::precisionFor(self::normalize($currency)));
    }
}
