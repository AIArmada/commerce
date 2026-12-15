<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Pure exchange-rate math shared by every ExchangeRateProvider.
 *
 * Rates are units per one base unit (for example, with base USD,
 * `['MYR' => 4.7]` prices one USD at 4.70 MYR). The base implies 1.0 when
 * unlisted. Unknown, zero, and negative rates resolve to null so callers
 * fail soft instead of converting with nonsense.
 */
final class ExchangeRateResolver
{
    /**
     * Units of $to per one unit of $from, or null when no rate is known.
     *
     * @param  array<string, mixed>  $rates
     * @param  array<string, mixed>  $history
     */
    public static function rate(
        string $base,
        array $rates,
        array $history,
        string $from,
        string $to,
        ?DateTimeInterface $asOf = null,
    ): ?float {
        $base = mb_strtoupper($base);
        $from = mb_strtoupper($from);
        $to = mb_strtoupper($to);

        if ($from === $to) {
            return 1.0;
        }

        $effective = self::ratesEffectiveAt($rates, $history, $asOf);

        $fromRate = self::unitsPerBase($effective, $base, $from);
        $toRate = self::unitsPerBase($effective, $base, $to);

        if ($fromRate === null || $toRate === null) {
            return null;
        }

        $rate = $toRate / $fromRate;

        return is_finite($rate) && $rate > 0 ? $rate : null;
    }

    /**
     * Historical snapshots effective on or before $asOf, without undated rates.
     *
     * @param  array<string, mixed>  $rates
     * @param  array<string, mixed>  $history
     * @return array<string, mixed>
     */
    private static function ratesEffectiveAt(array $rates, array $history, ?DateTimeInterface $asOf): array
    {
        if ($asOf === null) {
            return self::normalizeRates($rates);
        }

        $asOfDate = $asOf->format('Y-m-d');
        $snapshots = [];
        $rates = [];

        foreach ($history as $date => $snapshot) {
            if (! is_string($date) || ! is_array($snapshot) || $date > $asOfDate) {
                continue;
            }

            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                continue;
            }

            $snapshots[$date] = self::normalizeRates($snapshot);
        }

        ksort($snapshots);

        foreach ($snapshots as $snapshot) {
            foreach ($snapshot as $code => $value) {
                $rates[(string) $code] = $value;
            }
        }

        return $rates;
    }

    /**
     * @param  array<string, mixed>  $rates
     */
    private static function unitsPerBase(array $rates, string $base, string $code): ?float
    {
        if ($code === $base) {
            return 1.0;
        }

        $value = $rates[$code] ?? null;

        return is_numeric($value) && is_finite((float) $value) && (float) $value > 0 ? (float) $value : null;
    }

    private static function normalizeRates(array $rates): array
    {
        $normalized = [];

        foreach ($rates as $code => $value) {
            $key = mb_strtoupper(mb_trim((string) $code));
            if (array_key_exists($key, $normalized) && $normalized[$key] !== $value) {
                $normalized[$key] = null;

                continue;
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }
}
