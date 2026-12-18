<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Api;

use AIArmada\Affiliates\Enums\CommissionType;
use InvalidArgumentException;

final readonly class CommissionSchedule
{
    /** @var list<string> */
    private const PROMOTION_TYPES = ['percentage', 'flat', 'multiplier'];

    /** @param  list<array{type: string, value: int}>  $promotions */
    public function __construct(
        public CommissionType $defaultType,
        public int $defaultValue,
        public CommissionType $baseType,
        public int $baseValue,
        public ?int $tierRate,
        public array $promotions,
        public int $minimum,
        public ?int $maximum,
        public ?int $originalBasisMinor = null,
        public ?int $originalRevenueMinor = null,
        public ?string $policyVersionId = null,
        public bool $ratePolicyFrozen = false,
        public ?string $ratePolicyCapturedAt = null,
    ) {
        if ($this->minimum < 0 || ($this->maximum !== null && $this->maximum < 0)) {
            throw new InvalidArgumentException('Accepted commission bounds are invalid.');
        }

        self::assertValidPromotions($this->promotions);

        if (($this->originalBasisMinor === null) !== ($this->originalRevenueMinor === null)
            || ($this->originalBasisMinor !== null && $this->originalBasisMinor < 0)
            || ($this->originalRevenueMinor !== null && $this->originalRevenueMinor < 0)) {
            throw new InvalidArgumentException('Accepted commission terms record invalid original amounts.');
        }

        if (($this->policyVersionId !== null && $this->policyVersionId === '')
            || ($this->ratePolicyCapturedAt !== null && $this->ratePolicyCapturedAt === '')) {
            throw new InvalidArgumentException('Accepted commission terms record invalid policy provenance.');
        }
    }

    /** @return array{base: int, volume: int, promotion: int, final: int} */
    public function evaluate(int $revenueMinor): array
    {
        if ($revenueMinor < 0) {
            throw new InvalidArgumentException('Commission revenue must not be negative.');
        }

        $evaluation = $this->lineSchedule($revenueMinor)->evaluate();

        return [
            'base' => $evaluation['base'],
            'volume' => $evaluation['volume'],
            'promotion' => $evaluation['promotion'],
            'final' => $evaluation['final'],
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

        if ($this->originalBasisMinor === null || $this->originalRevenueMinor === null) {
            return $this->evaluate($newRevenueMinor)['final'];
        }

        if ($this->originalRevenueMinor <= 0) {
            throw new InvalidArgumentException('Accepted commission terms do not record the original revenue.');
        }

        if ($newRevenueMinor === $this->originalRevenueMinor) {
            return $this->evaluate($this->originalBasisMinor)['final'];
        }

        if ($this->originalBasisMinor !== $this->originalRevenueMinor) {
            throw new InvalidArgumentException('Aggregate commission corrections require authoritative corrected basis evidence when the original basis differs from revenue.');
        }

        return $this->evaluate($newRevenueMinor)['final'];
    }

    public function withOriginals(int $originalBasisMinor, int $originalRevenueMinor): self
    {
        return new self(
            $this->defaultType,
            $this->defaultValue,
            $this->baseType,
            $this->baseValue,
            $this->tierRate,
            $this->promotions,
            $this->minimum,
            $this->maximum,
            $originalBasisMinor,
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
            'default_type' => $this->defaultType->value,
            'default_value' => $this->defaultValue,
            'base_type' => $this->baseType->value,
            'base_value' => $this->baseValue,
            'tier_rate' => $this->tierRate,
            'promotions' => $this->promotions,
            'minimum' => $this->minimum,
            'maximum' => $this->maximum,
            ...($this->originalBasisMinor !== null && $this->originalRevenueMinor !== null ? [
                'original_basis_minor' => $this->originalBasisMinor,
                'original_revenue_minor' => $this->originalRevenueMinor,
            ] : []),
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
        $defaultType = $terms['default_type'] ?? null;
        $baseType = $terms['base_type'] ?? null;
        $defaultValue = $terms['default_value'] ?? null;
        $baseValue = $terms['base_value'] ?? null;
        $tier = $terms['tier_rate'] ?? null;
        $minimum = $terms['minimum'] ?? null;
        $maximum = $terms['maximum'] ?? null;
        $promotions = $terms['promotions'] ?? null;

        $defaultTypeEnum = is_string($defaultType) ? CommissionType::tryFrom($defaultType) : null;
        $baseTypeEnum = is_string($baseType) ? CommissionType::tryFrom($baseType) : null;

        if ($defaultTypeEnum === null || $baseTypeEnum === null
            || ! is_int($defaultValue) || ! is_int($baseValue)
            || ! array_key_exists('tier_rate', $terms) || ($tier !== null && ! is_int($tier))
            || ! is_int($minimum) || ! array_key_exists('maximum', $terms) || ($maximum !== null && ! is_int($maximum))
            || ! is_array($promotions) || ! array_is_list($promotions)) {
            throw new InvalidArgumentException('Accepted commission terms are missing or invalid.');
        }

        $hasOriginalBasis = array_key_exists('original_basis_minor', $terms);
        $hasOriginalRevenue = array_key_exists('original_revenue_minor', $terms);
        $originalBasis = null;
        $originalRevenue = null;

        if ($hasOriginalBasis || $hasOriginalRevenue) {
            $basisValue = $terms['original_basis_minor'] ?? null;
            $revenueValue = $terms['original_revenue_minor'] ?? null;

            if ($hasOriginalBasis !== $hasOriginalRevenue || ! is_int($basisValue) || ! is_int($revenueValue)) {
                throw new InvalidArgumentException('Accepted commission terms are missing or invalid.');
            }

            $originalBasis = $basisValue;
            $originalRevenue = $revenueValue;
        }

        $policyVersionId = $terms['policy_version_id'] ?? null;
        $ratePolicyFrozen = $terms['rate_policy_frozen'] ?? false;
        $ratePolicyCapturedAt = $terms['rate_policy_captured_at'] ?? null;

        if (($policyVersionId !== null && (! is_string($policyVersionId) || $policyVersionId === ''))
            || ! is_bool($ratePolicyFrozen)
            || ($ratePolicyCapturedAt !== null && (! is_string($ratePolicyCapturedAt) || $ratePolicyCapturedAt === ''))) {
            throw new InvalidArgumentException('Accepted commission terms are missing or invalid.');
        }

        $bonuses = [];

        foreach ($promotions as $promotion) {
            if (! is_array($promotion) || ! is_string($promotion['type'] ?? null) || ! is_int($promotion['value'] ?? null)) {
                throw new InvalidArgumentException('Accepted promotion terms are invalid.');
            }

            $bonuses[] = ['type' => $promotion['type'], 'value' => $promotion['value']];
        }

        return new self($defaultTypeEnum, $defaultValue, $baseTypeEnum, $baseValue, $tier, $bonuses, $minimum, $maximum, $originalBasis, $originalRevenue, $policyVersionId, $ratePolicyFrozen, $ratePolicyCapturedAt);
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

    private function lineSchedule(int $basisMinor, ?int $originalRevenueMinor = null): CommissionLineSchedule
    {
        return new CommissionLineSchedule(
            defaultType: $this->defaultType,
            defaultValue: $this->defaultValue,
            tierRate: $this->tierRate,
            promotions: $this->promotions,
            minimum: $this->minimum,
            maximum: $this->maximum,
            lines: [[
                'key' => 'aggregate',
                'basis_minor' => $basisMinor,
                'type' => $this->baseType,
                'value' => $this->baseValue,
                'rule_id' => null,
            ]],
            originalRevenueMinor: $originalRevenueMinor,
            policyVersionId: $this->policyVersionId,
            ratePolicyFrozen: $this->ratePolicyFrozen,
            ratePolicyCapturedAt: $this->ratePolicyCapturedAt,
        );
    }
}
