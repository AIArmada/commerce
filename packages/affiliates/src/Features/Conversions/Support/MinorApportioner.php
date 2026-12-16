<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Support;

use InvalidArgumentException;

final class MinorApportioner
{
    /**
     * Split a minor-unit total across weights with the largest-remainder method.
     *
     * Floors are exact integer divisions; leftover units go to the largest
     * fractional remainders, ties broken by input order, so the split is
     * deterministic and always sums back to the total.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function apportion(int $totalMinor, array $weights): array
    {
        if ($weights === []) {
            throw new InvalidArgumentException('Apportionment weights must be a non-empty list.');
        }

        foreach ($weights as $weight) {
            if ($weight < 0) {
                throw new InvalidArgumentException('Apportionment weights must not be negative.');
            }
        }

        $sign = $totalMinor < 0 ? -1 : 1;
        $total = abs($totalMinor);
        $weightSum = array_sum($weights);

        if ($weightSum === 0) {
            if ($total === 0) {
                return array_fill(0, count($weights), 0);
            }

            $shares = array_fill(0, count($weights), 0);
            $shares[0] = $sign * $total;

            return $shares;
        }

        $shares = [];
        $remainders = [];

        foreach ($weights as $index => $weight) {
            $numerator = $total * $weight;
            $shares[$index] = intdiv($numerator, $weightSum);
            $remainders[$index] = $numerator % $weightSum;
        }

        $leftover = $total - array_sum($shares);

        if ($leftover > 0) {
            $order = array_keys($remainders);
            usort($order, static fn (int $left, int $right): int => ($remainders[$right] <=> $remainders[$left]) ?: ($left <=> $right));

            for ($i = 0; $i < $leftover; $i++) {
                $shares[$order[$i % count($order)]]++;
            }
        }

        return array_values(array_map(static fn (int $share): int => $sign * $share, $shares));
    }

    /**
     * @param  list<int>  $rowTotals
     * @param  list<int>  $columnWeights
     * @return list<list<int>>
     */
    public static function apportionMatrix(array $rowTotals, array $columnWeights): array
    {
        $columns = self::apportion(array_sum($rowTotals), $columnWeights);
        $remaining = $rowTotals;
        $matrix = array_fill(0, count($rowTotals), []);

        foreach ($columns as $column) {
            $shares = self::apportion($column, array_values($remaining));

            foreach ($shares as $index => $share) {
                $matrix[$index][] = $share;
                $remaining[$index] -= $share;
            }
        }

        return $matrix;
    }

    /**
     * Convert exact weighted amounts to integers conserving the rounded total.
     *
     * Floors every amount, then hands leftover units to the largest fractional
     * remainders (ties broken by input order) until the parts sum to the
     * rounded total of the exact amounts.
     *
     * @param  list<float>  $exactAmounts
     * @return list<int>
     */
    public static function apportionWeightedTotals(array $exactAmounts): array
    {
        if ($exactAmounts === []) {
            return [];
        }

        foreach ($exactAmounts as $amount) {
            if ($amount < 0.0) {
                throw new InvalidArgumentException('Weighted apportionment amounts must not be negative.');
            }
        }

        $target = (int) round(array_sum($exactAmounts));
        $shares = array_map(static fn (float $amount): int => (int) floor($amount), $exactAmounts);
        $remainders = array_map(static fn (int $index): float => $exactAmounts[$index] - $shares[$index], array_keys($exactAmounts));

        $leftover = $target - array_sum($shares);

        if ($leftover > 0) {
            $order = array_keys($remainders);
            usort($order, static fn (int $left, int $right): int => ($remainders[$right] <=> $remainders[$left]) ?: ($left <=> $right));

            for ($i = 0; $i < $leftover; $i++) {
                $shares[$order[$i % count($order)]]++;
            }
        }

        return array_values($shares);
    }
}
