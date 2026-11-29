<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime\Conditions\Pipeline;

use AIArmada\Cart\Conditions\Enums\ConditionPhase;

final readonly class ConditionPipelineResult
{
    /**
     * @param  array<string, ConditionPhaseResult>  $phases
     * @param  array<int|string, int>  $itemTotals
     * @param  list<ConditionAdjustment>  $adjustments
     */
    public function __construct(
        public int $initialAmount,
        public int $finalAmount,
        private array $phases,
        private array $itemTotals = [],
        private int $shippingAmount = 0,
        private array $adjustments = [],
    ) {}

    /**
     * @return array<string, ConditionPhaseResult>
     */
    public function phases(): array
    {
        return $this->phases;
    }

    public function getPhaseResult(ConditionPhase | string $phase): ?ConditionPhaseResult
    {
        $key = $phase instanceof ConditionPhase ? $phase->value : (string) $phase;

        return $this->phases[$key] ?? null;
    }

    public function subtotal(): int
    {
        return $this->getPhaseResult(ConditionPhase::CART_SUBTOTAL)?->finalAmount
            ?? $this->initialAmount;
    }

    public function shippingTotal(): int
    {
        return $this->shippingAmount;
    }

    /** @return array<int|string, int> */
    public function itemTotals(): array
    {
        return $this->itemTotals;
    }

    /** @return list<ConditionAdjustment> */
    public function conditionAdjustments(): array
    {
        return $this->adjustments;
    }

    public function conditionDelta(string $name): int
    {
        $delta = 0;

        foreach ($this->adjustments as $adjustment) {
            if ($adjustment->name === $name) {
                $delta += $adjustment->delta;
            }
        }

        return $delta;
    }

    public function discountTotal(bool $includeAttached = true): int
    {
        $discount = 0;

        foreach ($this->adjustments as $adjustment) {
            if ($this->countsTowardsOrderTotal($adjustment, $includeAttached)
                && $adjustment->type !== 'tax' && $adjustment->delta < 0) {
                $discount -= $adjustment->delta;
            }
        }

        return $discount;
    }

    public function taxTotal(bool $includeAttached = true): int
    {
        $tax = 0;

        foreach ($this->adjustments as $adjustment) {
            if ($this->countsTowardsOrderTotal($adjustment, $includeAttached) && $adjustment->type === 'tax') {
                $tax += $adjustment->delta;
            }
        }

        return max(0, $tax);
    }

    private function countsTowardsOrderTotal(ConditionAdjustment $adjustment, bool $includeAttached): bool
    {
        return ! $adjustment->shippingBucket
            && ($includeAttached || $adjustment->attachedItemId === null)
            && ($adjustment->attachedItemId !== null || $adjustment->phase->order() <= ConditionPhase::GRAND_TOTAL->order());
    }

    public function total(): int
    {
        return $this->getPhaseResult(ConditionPhase::GRAND_TOTAL)?->finalAmount
            ?? $this->finalAmount;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'initial_amount' => $this->initialAmount,
            'final_amount' => $this->finalAmount,
            'item_totals' => $this->itemTotals,
            'shipping_total' => $this->shippingAmount,
            'condition_adjustments' => array_map(static fn (ConditionAdjustment $adjustment): array => $adjustment->toArray(), $this->adjustments),
            'phases' => array_map(
                static fn (ConditionPhaseResult $result) => $result->toArray(),
                $this->phases
            ),
        ];
    }
}
