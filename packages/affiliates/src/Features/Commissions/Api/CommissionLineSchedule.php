<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Api;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Support\PercentageScale;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

final readonly class CommissionLineSchedule
{
    /** @var list<string> */
    private const PROMOTION_TYPES = ['percentage', 'flat', 'multiplier'];

    /**
     * @param  list<array{type: string, value: int}>  $promotions
     * @param  list<array{key: string, basis_minor: int, type: CommissionType, value: int, rule_id: string|null}>  $lines
     */
    public function __construct(
        public CommissionType $defaultType,
        public int $defaultValue,
        public ?int $tierRate,
        public array $promotions,
        public int $minimum,
        public ?int $maximum,
        public array $lines,
        public ?int $originalRevenueMinor = null,
        public ?string $policyVersionId = null,
        public bool $ratePolicyFrozen = false,
        public ?string $ratePolicyCapturedAt = null,
    ) {
        self::assertValidBounds($this->minimum, $this->maximum);
        self::assertValidPromotions($this->promotions);
        self::assertValidLines($this->lines);

        if ($this->originalRevenueMinor !== null && $this->originalRevenueMinor < 0) {
            throw new InvalidArgumentException('Accepted line commission terms record an invalid original revenue.');
        }

        if (($this->policyVersionId !== null && $this->policyVersionId === '')
            || ($this->ratePolicyCapturedAt !== null && $this->ratePolicyCapturedAt === '')) {
            throw new InvalidArgumentException('Accepted commission terms record invalid policy provenance.');
        }
    }

    /** @return array{lines: list<array{key: string, basis_minor: int, base_minor: int, volume_minor: int, rule_id: string|null, commission_type: string, commission_value: int}>, base: int, volume: int, promotion: int, final: int, fixed_applied_rule_ids: list<string>} */
    public function evaluate(): array
    {
        $fixedApplied = [];
        $remainingFixedDefault = $this->defaultType === CommissionType::Fixed
            ? BigInteger::of($this->defaultValue)
            : BigInteger::zero();
        $eventBase = BigInteger::zero();
        $eventVolume = BigInteger::zero();
        $lineResults = [];

        foreach ($this->lines as $line) {
            $basis = BigInteger::of($line['basis_minor']);

            if ($line['type'] === CommissionType::Fixed) {
                $fixedKey = $line['rule_id'] ?? '__default__';

                if (isset($fixedApplied[$fixedKey])) {
                    $base = BigInteger::zero();
                } else {
                    $fixedApplied[$fixedKey] = true;
                    $base = BigInteger::of($line['value']);
                }
            } else {
                $base = self::percentage($line['value'], $basis);
            }

            $volume = BigInteger::zero();

            if ($this->tierRate !== null) {
                $tierMinor = self::percentage($this->tierRate, $basis);
                $defaultPrice = $this->defaultType === CommissionType::Percentage
                    ? self::percentage($this->defaultValue, $basis)
                    : ($tierMinor->isLessThan($remainingFixedDefault) ? $tierMinor : $remainingFixedDefault);

                if ($this->defaultType === CommissionType::Fixed) {
                    $remainingFixedDefault = $remainingFixedDefault->minus($defaultPrice);
                }

                $volume = $tierMinor->minus($defaultPrice);

                if ($volume->isLessThan(0)) {
                    $volume = BigInteger::zero();
                }
            }

            $eventBase = $eventBase->plus($base);
            $eventVolume = $eventVolume->plus($volume);

            $lineResults[] = [
                'key' => $line['key'],
                'basis_minor' => $line['basis_minor'],
                'base_minor' => $base->toInt(),
                'volume_minor' => $volume->toInt(),
                'rule_id' => $line['rule_id'],
                'commission_type' => $line['type']->value,
                'commission_value' => $line['value'],
            ];
        }

        $promotionTotal = BigInteger::zero();

        foreach ($this->promotions as $promotion) {
            $promotionTotal = $promotionTotal->plus(match ($promotion['type']) {
                'percentage' => self::percentage($promotion['value'], $eventBase),
                'flat' => BigInteger::of($promotion['value']),
                'multiplier' => $eventBase->multipliedBy(BigInteger::of($promotion['value'])->minus(100))->dividedBy(100, RoundingMode::HalfUp),
                default => throw new InvalidArgumentException('Accepted promotion terms are invalid.'),
            });
        }

        $amount = $eventBase->plus($eventVolume)->plus($promotionTotal);
        $bounded = $amount->isLessThan(0) ? BigInteger::zero() : $amount;

        if ($this->maximum !== null && $bounded->isGreaterThan($this->maximum)) {
            $bounded = BigInteger::of($this->maximum);
        }

        $final = $amount->isZero() ? 0 : max($this->minimum, $bounded->toInt());

        return [
            'lines' => $lineResults,
            'base' => $eventBase->toInt(),
            'volume' => $eventVolume->toInt(),
            'promotion' => $promotionTotal->toInt(),
            'final' => $final,
            'fixed_applied_rule_ids' => array_keys($fixedApplied),
        ];
    }

    public function reprice(int $newRevenueMinor): int
    {
        if ($newRevenueMinor < 0) {
            throw new InvalidArgumentException('Commission revenue must not be negative.');
        }

        if ($newRevenueMinor === 0) {
            return 0;
        }

        if ($this->originalRevenueMinor === null || $this->originalRevenueMinor <= 0) {
            throw new InvalidArgumentException('Accepted line commission terms do not record the original revenue.');
        }

        if ($this->originalRevenueMinor === $newRevenueMinor) {
            return $this->evaluate()['final'];
        }

        if (self::hasAmbiguousMixedRates($this->lines)) {
            throw new InvalidArgumentException('Mixed-rate line commission corrections require authoritative corrected line evidence.');
        }

        if ($this->lines !== [] && ! self::basisEqualsRevenue($this->lines, $this->originalRevenueMinor)) {
            throw new InvalidArgumentException('Line commission corrections require authoritative corrected line evidence when the recorded basis differs from revenue.');
        }

        $scaledBases = self::scaledBases($this->lines, $this->originalRevenueMinor, $newRevenueMinor);
        $lines = [];

        foreach ($this->lines as $index => $line) {
            $lines[] = [
                'key' => $line['key'],
                'basis_minor' => $scaledBases[$index],
                'type' => $line['type'],
                'value' => $line['value'],
                'rule_id' => $line['rule_id'],
            ];
        }

        return new self(
            $this->defaultType,
            $this->defaultValue,
            $this->tierRate,
            $this->promotions,
            $this->minimum,
            $this->maximum,
            $lines,
            $this->originalRevenueMinor,
            $this->policyVersionId,
            $this->ratePolicyFrozen,
            $this->ratePolicyCapturedAt,
        )->evaluate()['final'];
    }

    public function withOriginalRevenue(int $originalRevenueMinor): self
    {
        return new self(
            $this->defaultType,
            $this->defaultValue,
            $this->tierRate,
            $this->promotions,
            $this->minimum,
            $this->maximum,
            $this->lines,
            $originalRevenueMinor,
            $this->policyVersionId,
            $this->ratePolicyFrozen,
            $this->ratePolicyCapturedAt,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'mode' => 'order_lines',
            'default_type' => $this->defaultType->value,
            'default_value' => $this->defaultValue,
            'tier_rate' => $this->tierRate,
            'promotions' => $this->promotions,
            'minimum' => $this->minimum,
            'maximum' => $this->maximum,
            'lines' => array_map(static fn (array $line): array => [
                'key' => $line['key'],
                'basis_minor' => $line['basis_minor'],
                'commission_type' => $line['type']->value,
                'commission_value' => $line['value'],
                'rule_id' => $line['rule_id'],
            ], $this->lines),
            ...($this->originalRevenueMinor !== null ? ['original_revenue_minor' => $this->originalRevenueMinor] : []),
            ...($this->policyVersionId !== null || $this->ratePolicyFrozen || $this->ratePolicyCapturedAt !== null ? [
                'policy_version_id' => $this->policyVersionId,
                'rate_policy_frozen' => $this->ratePolicyFrozen,
                'rate_policy_captured_at' => $this->ratePolicyCapturedAt,
            ] : []),
        ];
    }

    /** @param  array<string, mixed>  $terms */
    public static function fromArray(array $terms): self
    {
        if (($terms['mode'] ?? null) !== 'order_lines') {
            throw new InvalidArgumentException('Accepted line commission terms are missing or invalid.');
        }

        $defaultType = $terms['default_type'] ?? null;
        $defaultValue = $terms['default_value'] ?? null;
        $tierRate = $terms['tier_rate'] ?? null;
        $minimum = $terms['minimum'] ?? null;
        $maximum = $terms['maximum'] ?? null;
        $promotions = $terms['promotions'] ?? null;
        $lines = $terms['lines'] ?? null;
        $originalRevenue = $terms['original_revenue_minor'] ?? null;
        $policyVersionId = $terms['policy_version_id'] ?? null;
        $ratePolicyFrozen = $terms['rate_policy_frozen'] ?? false;
        $ratePolicyCapturedAt = $terms['rate_policy_captured_at'] ?? null;

        if (($policyVersionId !== null && (! is_string($policyVersionId) || $policyVersionId === ''))
            || ! is_bool($ratePolicyFrozen)
            || ($ratePolicyCapturedAt !== null && (! is_string($ratePolicyCapturedAt) || $ratePolicyCapturedAt === ''))) {
            throw new InvalidArgumentException('Accepted line commission terms are missing or invalid.');
        }

        $defaultTypeEnum = is_string($defaultType) ? CommissionType::tryFrom($defaultType) : null;

        if ($defaultTypeEnum === null || ! is_int($defaultValue)
            || ! array_key_exists('tier_rate', $terms) || ($tierRate !== null && ! is_int($tierRate))
            || ! is_int($minimum) || ! array_key_exists('maximum', $terms) || ($maximum !== null && ! is_int($maximum))
            || ! is_array($promotions) || ! array_is_list($promotions)
            || ! is_array($lines) || ! array_is_list($lines)
            || ($originalRevenue !== null && ! is_int($originalRevenue))) {
            throw new InvalidArgumentException('Accepted line commission terms are missing or invalid.');
        }

        $acceptedPromotions = [];

        foreach ($promotions as $promotion) {
            if (! is_array($promotion) || ! is_string($promotion['type'] ?? null) || ! is_int($promotion['value'] ?? null)) {
                throw new InvalidArgumentException('Accepted promotion terms are invalid.');
            }

            $acceptedPromotions[] = ['type' => $promotion['type'], 'value' => $promotion['value']];
        }

        $acceptedLines = [];
        $seenKeys = [];

        foreach ($lines as $line) {
            $key = is_array($line) ? ($line['key'] ?? null) : null;
            $basis = is_array($line) ? ($line['basis_minor'] ?? null) : null;
            $type = is_array($line) ? ($line['commission_type'] ?? null) : null;
            $value = is_array($line) ? ($line['commission_value'] ?? null) : null;
            $ruleId = is_array($line) ? ($line['rule_id'] ?? null) : null;

            if (! is_array($line) || ! array_key_exists('rule_id', $line)
                || ! is_string($key) || $key === '' || isset($seenKeys[$key])
                || ! is_int($basis) || ! is_string($type) || ! is_int($value)
                || ($ruleId !== null && (! is_string($ruleId) || $ruleId === ''))) {
                throw new InvalidArgumentException('Accepted line commission terms are invalid.');
            }

            $typeEnum = CommissionType::tryFrom($type);

            if ($typeEnum === null) {
                throw new InvalidArgumentException('Accepted line commission terms are invalid.');
            }

            $seenKeys[$key] = true;
            $acceptedLines[] = [
                'key' => $key,
                'basis_minor' => $basis,
                'type' => $typeEnum,
                'value' => $value,
                'rule_id' => $ruleId,
            ];
        }

        return new self($defaultTypeEnum, $defaultValue, $tierRate, $acceptedPromotions, $minimum, $maximum, $acceptedLines, $originalRevenue, $policyVersionId, $ratePolicyFrozen, $ratePolicyCapturedAt);
    }

    /**
     * @param  list<array{key: string, basis_minor: int, type: CommissionType, value: int, rule_id: string|null}>  $lines
     */
    private static function hasAmbiguousMixedRates(array $lines): bool
    {
        $rates = [];
        $fixedKeys = [];

        foreach ($lines as $line) {
            $rates[$line['type']->value . ':' . $line['value']] = true;

            if ($line['type'] === CommissionType::Fixed) {
                $fixedKeys[$line['rule_id'] ?? '__default__'] = true;
            }
        }

        return count($rates) > 1 || count($fixedKeys) > 1;
    }

    /**
     * @param  list<array{key: string, basis_minor: int, type: CommissionType, value: int, rule_id: string|null}>  $lines
     */
    private static function basisEqualsRevenue(array $lines, int $revenueMinor): bool
    {
        $totalBasis = BigInteger::zero();

        foreach ($lines as $line) {
            $totalBasis = $totalBasis->plus($line['basis_minor']);
        }

        $revenue = BigInteger::of($revenueMinor);

        return ! $totalBasis->isLessThan($revenue) && ! $totalBasis->isGreaterThan($revenue);
    }

    private static function percentage(int $value, BigInteger $amount): BigInteger
    {
        return PercentageScale::applyBigInteger($value, $amount);
    }

    /**
     * @param  list<array{key: string, basis_minor: int, type: CommissionType, value: int, rule_id: string|null}>  $lines
     * @return list<int>
     */
    private static function scaledBases(array $lines, int $originalRevenueMinor, int $newRevenueMinor): array
    {
        $totalBasis = BigInteger::zero();

        foreach ($lines as $line) {
            $totalBasis = $totalBasis->plus($line['basis_minor']);
        }

        if ($totalBasis->isZero()) {
            return array_fill(0, count($lines), 0);
        }

        $scaledTotal = $totalBasis->multipliedBy($newRevenueMinor)->dividedBy($originalRevenueMinor, RoundingMode::HalfUp);
        $shares = [];
        $remainders = [];
        $shareSum = BigInteger::zero();

        foreach ($lines as $index => $line) {
            $numerator = $scaledTotal->multipliedBy($line['basis_minor']);
            $share = $numerator->dividedBy($totalBasis, RoundingMode::Down);
            $shares[$index] = $share;
            $remainders[$index] = $numerator->minus($share->multipliedBy($totalBasis));
            $shareSum = $shareSum->plus($share);
        }

        $leftover = $scaledTotal->minus($shareSum)->toInt();
        $order = array_keys($remainders);

        usort($order, static function (int $left, int $right) use ($remainders): int {
            if ($remainders[$left]->isGreaterThan($remainders[$right])) {
                return -1;
            }

            if ($remainders[$right]->isGreaterThan($remainders[$left])) {
                return 1;
            }

            return $left <=> $right;
        });

        for ($i = 0; $i < $leftover; $i++) {
            $shares[$order[$i]] = $shares[$order[$i]]->plus(1);
        }

        return array_values(array_map(static fn (BigInteger $share): int => $share->toInt(), $shares));
    }

    private static function assertValidBounds(int $minimum, ?int $maximum): void
    {
        if ($minimum < 0 || ($maximum !== null && $maximum < 0)) {
            throw new InvalidArgumentException('Accepted commission bounds are invalid.');
        }
    }

    /** @param array<mixed> $promotions */
    private static function assertValidPromotions(array $promotions): void
    {
        if (! array_is_list($promotions)) {
            throw new InvalidArgumentException('Accepted promotion terms are invalid.');
        }

        foreach ($promotions as $promotion) {
            if (! is_array($promotion) || count($promotion) !== 2
                || ! in_array($promotion['type'] ?? null, self::PROMOTION_TYPES, true)
                || ! is_int($promotion['value'] ?? null)) {
                throw new InvalidArgumentException('Accepted promotion terms are invalid.');
            }
        }
    }

    /** @param array<mixed> $lines */
    private static function assertValidLines(array $lines): void
    {
        if (! array_is_list($lines)) {
            throw new InvalidArgumentException('Accepted line commission terms are invalid.');
        }

        $seenKeys = [];

        foreach ($lines as $line) {
            if (! is_array($line)) {
                throw new InvalidArgumentException('Accepted line commission terms are invalid.');
            }

            $key = $line['key'] ?? null;
            $basis = $line['basis_minor'] ?? null;
            $type = $line['type'] ?? null;
            $value = $line['value'] ?? null;
            $ruleId = $line['rule_id'] ?? null;

            if (! array_key_exists('rule_id', $line)
                || ! is_string($key) || $key === '' || isset($seenKeys[$key])
                || ! is_int($basis) || $basis < 0
                || ! $type instanceof CommissionType
                || ! is_int($value)
                || ($ruleId !== null && (! is_string($ruleId) || $ruleId === ''))) {
                throw new InvalidArgumentException('Accepted line commission terms are invalid.');
            }

            $seenKeys[$key] = true;
        }
    }
}
