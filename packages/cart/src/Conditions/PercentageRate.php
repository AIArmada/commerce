<?php

declare(strict_types=1);

namespace AIArmada\Cart\Conditions;

use AIArmada\Cart\Exceptions\InvalidCartConditionException;
use InvalidArgumentException;

final readonly class PercentageRate
{
    public const SCALE = 10000;

    /**
     * @param  int  $basisPoints  The percentage in basis points (e.g., 1000 = 10%)
     */
    public function __construct(
        public int $basisPoints
    ) {}

    public static function fromPercentString(string $value): self
    {
        $value = mb_trim($value);

        if (str_starts_with($value, '%')) {
            $numericPart = mb_substr($value, 1);

            if (! is_numeric($numericPart)) {
                throw new InvalidCartConditionException("Invalid percentage value: {$value}");
            }

            $floatValue = (float) $numericPart;

            if (! is_finite($floatValue)) {
                throw new InvalidCartConditionException("Invalid percentage value: {$value}");
            }

            return new self((int) round($floatValue * 100));
        }

        if (! str_ends_with($value, '%')) {
            throw new InvalidCartConditionException("Percentage value must contain '%': {$value}");
        }

        $numericPart = mb_substr($value, 0, -1);

        $sign = 1;
        if (str_starts_with($numericPart, '-')) {
            $sign = -1;
            $numericPart = mb_substr($numericPart, 1);
        } elseif (str_starts_with($numericPart, '+')) {
            $numericPart = mb_substr($numericPart, 1);
        }

        if (! is_numeric($numericPart)) {
            throw new InvalidCartConditionException("Invalid percentage value: {$value}");
        }

        $floatValue = (float) $numericPart;

        if (! is_finite($floatValue)) {
            throw new InvalidCartConditionException("Invalid percentage value: {$value}");
        }

        $basisPoints = (int) round($floatValue * 100) * $sign;

        return new self($basisPoints);
    }

    public static function fromBasisPoints(int $basisPoints): self
    {
        return new self($basisPoints);
    }

    public static function fromDecimal(float $decimal): self
    {
        return new self((int) round($decimal * self::SCALE));
    }

    /**
     * Apply this percentage to an amount and return the adjustment (not the new total).
     *
     * @param  int  $amountCents  The base amount in cents
     * @param  string  $roundingMode  Rounding mode: half_up, half_even, floor, ceil
     * @return int The adjustment amount (positive for additions, negative for discounts)
     */
    public function calculateAdjustment(int $amountCents, string $roundingMode = 'half_up'): int
    {
        $raw = $amountCents * $this->basisPoints;

        return $this->roundDivide($raw, self::SCALE, $roundingMode);
    }

    /**
     * Apply this percentage to an amount and return the new total.
     *
     * @param  int  $amountCents  The base amount in cents
     * @param  string  $roundingMode  Rounding mode: half_up, half_even, floor, ceil
     * @return int The new total after applying the percentage
     */
    public function apply(int $amountCents, string $roundingMode = 'half_up'): int
    {
        $adjustment = $this->calculateAdjustment($amountCents, $roundingMode);

        return $amountCents + $adjustment;
    }

    public function toDecimal(): float
    {
        return $this->basisPoints / self::SCALE;
    }

    public function toPercent(): float
    {
        return $this->basisPoints / 100;
    }

    public function toPercentString(bool $includeSign = false): string
    {
        $percent = abs($this->basisPoints) / 100;
        $formatted = number_format($percent, 2, '.', '');

        if ($this->basisPoints < 0) {
            return '-' . $formatted . '%';
        }

        if ($includeSign && $this->basisPoints > 0) {
            return '+' . $formatted . '%';
        }

        return $formatted . '%';
    }

    public function isDiscount(): bool
    {
        return $this->basisPoints < 0;
    }

    public function isCharge(): bool
    {
        return $this->basisPoints > 0;
    }

    public function isZero(): bool
    {
        return $this->basisPoints === 0;
    }

    private function roundDivide(int $numerator, int $denominator, string $mode): int
    {
        if ($denominator === 0) {
            throw new InvalidArgumentException('Division by zero');
        }

        return match ($mode) {
            'half_up' => $this->roundHalfUp($numerator, $denominator),
            'half_even' => $this->roundHalfEven($numerator, $denominator),
            'floor' => intdiv($numerator, $denominator),
            'ceil' => (int) ceil($numerator / $denominator),
            default => $this->roundHalfUp($numerator, $denominator),
        };
    }

    private function roundHalfUp(int $numerator, int $denominator): int
    {
        $sign = ($numerator >= 0) === ($denominator >= 0) ? 1 : -1;
        $absNum = abs($numerator);
        $absDen = abs($denominator);

        return $sign * intdiv($absNum + intdiv($absDen, 2), $absDen);
    }

    private function roundHalfEven(int $numerator, int $denominator): int
    {
        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator % $denominator;
        $halfDenom = intdiv($denominator, 2);

        if (abs($remainder) === $halfDenom) {
            return ($quotient % 2 === 0) ? $quotient : $quotient + ($numerator >= 0 ? 1 : -1);
        }

        if (abs($remainder) > $halfDenom) {
            return $quotient + ($numerator >= 0 ? 1 : -1);
        }

        return $quotient;
    }
}
