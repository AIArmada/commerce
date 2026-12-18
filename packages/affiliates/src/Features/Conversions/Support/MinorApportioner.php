<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Support;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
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
        $total = BigInteger::of($totalMinor)->abs();
        $weightSum = BigInteger::zero();

        foreach ($weights as $weight) {
            $weightSum = $weightSum->plus($weight);
        }

        if ($weightSum->isZero()) {
            if ($total->isZero()) {
                return array_fill(0, count($weights), 0);
            }

            $shares = array_fill(0, count($weights), 0);
            $shares[0] = $sign * $total->toInt();

            return $shares;
        }

        $shares = [];
        $remainders = [];

        foreach ($weights as $index => $weight) {
            $numerator = $total->multipliedBy($weight);
            $share = $numerator->dividedBy($weightSum, RoundingMode::Down);
            $shares[$index] = $share->toInt();
            $remainders[$index] = $numerator->minus($share->multipliedBy($weightSum));
        }

        $leftover = $total->minus(array_sum($shares))->toInt();

        if ($leftover > 0) {
            $order = array_keys($remainders);
            usort($order, static function (int $left, int $right) use ($remainders): int {
                if ($remainders[$right]->isGreaterThan($remainders[$left])) {
                    return 1;
                }

                if ($remainders[$left]->isGreaterThan($remainders[$right])) {
                    return -1;
                }

                return $left <=> $right;
            });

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
