<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services;

/**
 * Postcode patterns support exact values, `*` wildcards, and numeric ranges.
 *
 * Matching is case-insensitive and ignores surrounding whitespace. Internal
 * spaces and hyphens are significant and match literally; ZIP+4 values such as
 * `10001-1234` must use an exact value or a wildcard, not a numeric range.
 * A `?` or bracketed character is literal, never a wildcard.
 */
final class PostcodeMatcher
{
    private const int MAX_POSTCODE_LENGTH = 255;

    private const int MAX_PATTERN_LENGTH = 255;

    public static function matches(string $postcode, string $pattern): bool
    {
        $postcode = mb_strtoupper(mb_trim($postcode));
        $pattern = mb_strtoupper(mb_trim($pattern));

        if ($postcode === '' || $pattern === ''
            || mb_strlen($postcode) > self::MAX_POSTCODE_LENGTH
            || mb_strlen($pattern) > self::MAX_PATTERN_LENGTH) {
            return false;
        }

        if ($postcode === $pattern) {
            return true;
        }

        if (str_contains($pattern, '*')) {
            return self::matchesWildcard($postcode, $pattern);
        }

        if (! str_contains($pattern, '-')) {
            return false;
        }

        [$start, $end] = array_map(mb_trim(...), explode('-', $pattern, 2));
        $format = '/^([A-Z0-9]*[A-Z])?([0-9]+)$/D';

        if (preg_match($format, $start, $lower) !== 1
            || preg_match($format, $end, $upper) !== 1
            || preg_match($format, $postcode, $value) !== 1
            || $lower[1] !== $upper[1]
            || $value[1] !== $lower[1]) {
            return false;
        }

        return self::compareDigits($value[2], $lower[2]) >= 0
            && self::compareDigits($value[2], $upper[2]) <= 0;
    }

    private static function matchesWildcard(string $postcode, string $pattern): bool
    {
        $segments = explode('*', $pattern);
        $first = array_shift($segments);
        $last = array_pop($segments);

        if (! str_starts_with($postcode, $first) || ! str_ends_with($postcode, $last)) {
            return false;
        }

        $offset = mb_strlen($first);
        $end = mb_strlen($postcode) - mb_strlen($last);

        if ($end < $offset) {
            return false;
        }

        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }

            $found = mb_strpos($postcode, $segment, $offset);

            if ($found === false || $found > $end) {
                return false;
            }

            $offset = $found + mb_strlen($segment);
        }

        return $offset <= $end;
    }

    private static function compareDigits(string $left, string $right): int
    {
        $left = mb_ltrim($left, '0');
        $right = mb_ltrim($right, '0');

        return mb_strlen($left) <=> mb_strlen($right) ?: strcmp($left, $right);
    }
}
