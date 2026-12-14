<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Api;

use AIArmada\Affiliates\Enums\CommissionType;
use InvalidArgumentException;

final readonly class CommissionSchedule
{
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
    ) {}

    /** @return array{base: int, volume: int, promotion: int, final: int} */
    public function evaluate(int $revenueMinor): array
    {
        if ($revenueMinor < 0) {
            throw new InvalidArgumentException('Commission revenue must not be negative.');
        }

        $base = self::price($this->baseType, $this->baseValue, $revenueMinor);
        $default = self::price($this->defaultType, $this->defaultValue, $revenueMinor);
        $volume = $this->tierRate === null ? 0 : max(0, self::price(CommissionType::Percentage, $this->tierRate, $revenueMinor) - $default);
        $promotion = 0;

        foreach ($this->promotions as $terms) {
            $promotion += match ($terms['type']) {
                'percentage' => (int) round($base * $terms['value'] / 10000),
                'flat' => $terms['value'],
                'multiplier' => (int) round($base * ($terms['value'] / 100 - 1)),
                default => 0,
            };
        }

        $amount = $base + $volume + $promotion;
        $final = $amount === 0 ? 0 : max($this->minimum, min($this->maximum ?? PHP_INT_MAX, max(0, $amount)));

        return ['base' => $base, 'volume' => $volume, 'promotion' => $promotion, 'final' => $final];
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

        if (! is_string($defaultType) || ! is_string($baseType)
            || ! is_int($defaultValue) || ! is_int($baseValue)
            || ($tier !== null && ! is_int($tier))
            || ! is_int($minimum) || ($maximum !== null && ! is_int($maximum))
            || ! is_array($promotions) || ! array_is_list($promotions)) {
            throw new InvalidArgumentException('Accepted commission terms are missing or invalid.');
        }

        $bonuses = [];

        foreach ($promotions as $promotion) {
            if (! is_array($promotion) || ! is_string($promotion['type'] ?? null) || ! is_int($promotion['value'] ?? null)) {
                throw new InvalidArgumentException('Accepted promotion terms are invalid.');
            }

            $bonuses[] = ['type' => $promotion['type'], 'value' => $promotion['value']];
        }

        return new self(CommissionType::from($defaultType), $defaultValue, CommissionType::from($baseType), $baseValue, $tier, $bonuses, $minimum, $maximum);
    }

    private static function price(CommissionType $type, int $value, int $revenueMinor): int
    {
        return match ($type) {
            CommissionType::Percentage => (int) round($revenueMinor * $value / 10000),
            CommissionType::Fixed => $value,
        };
    }
}
