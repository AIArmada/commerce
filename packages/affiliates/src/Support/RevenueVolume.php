<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support;

use AIArmada\CommerceSupport\Support\CurrencyConverter;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

final class RevenueVolume
{
    /**
     * Fold grouped aggregate rows into per-currency minor-unit totals.
     *
     * @param  iterable<object>  $rows
     * @return array<string, int>
     */
    public static function foldRows(iterable $rows, string $fallback, string $currencyKey = 'currency', string $amountKey = 'total'): array
    {
        $byCurrency = [];

        foreach ($rows as $row) {
            $values = $row instanceof Model ? $row->getAttributes() : get_object_vars($row);
            $code = $values[$currencyKey] ?? null;
            $amount = $values[$amountKey] ?? 0;

            if (! is_string($code) || mb_trim($code) === '') {
                $code = $fallback;
            } else {
                $code = mb_strtoupper(mb_trim($code));
            }

            $byCurrency[$code] = ($byCurrency[$code] ?? 0) + (int) $amount;
        }

        return $byCurrency;
    }

    /**
     * Volume measurable in the reference currency: the converted total when
     * every leg has a rate, otherwise the reference-currency leg alone.
     *
     * @param  array<string, int>  $byCurrency
     */
    public static function measurableIn(array $byCurrency, string $reference, ?DateTimeInterface $asOf = null): int
    {
        if ($byCurrency === []) {
            return 0;
        }

        $converted = app(CurrencyConverter::class)->totalMinor($byCurrency, $reference, $asOf);

        if ($converted !== null) {
            return $converted;
        }

        return $byCurrency[mb_strtoupper($reference)] ?? 0;
    }

    public static function default(): string
    {
        return mb_strtoupper((string) config('affiliates.currency.default', 'MYR'));
    }
}
