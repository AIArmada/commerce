<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime\Conditions\Pipeline;

use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Models\CartItem;

final class ConditionPipelineState
{
    /** @var array<int|string, CartItem> */
    private array $items = [];

    /** @var array<int|string, int> */
    private array $itemTotals = [];

    /** @var list<ConditionAdjustment> */
    private array $adjustments = [];

    private int $shippingTotal = 0;

    /** @param iterable<CartItem> $items */
    public function __construct(iterable $items)
    {
        foreach ($items as $item) {
            $this->items[$item->id] = $item;
            $this->itemTotals[$item->id] = $item->calculateRawSubtotal(function (CartCondition $condition, int $delta) use ($item): void {
                $this->record($condition, $delta, attachedItemId: $item->id);
            });
        }
    }

    /** @return array<int|string, CartItem> */
    public function items(): array
    {
        return $this->items;
    }

    /** @return array<int|string, int> */
    public function itemTotals(): array
    {
        return $this->itemTotals;
    }

    /** @param array<int|string, int> $totals */
    public function setItemTotals(array $totals): void
    {
        $this->itemTotals = $totals;
    }

    public function shippingTotal(): int
    {
        return $this->shippingTotal;
    }

    public function setShippingTotal(int $amount): void
    {
        $this->shippingTotal = $amount;
    }

    public function record(CartCondition $condition, int $delta, bool $shippingBucket = false, ?string $attachedItemId = null): void
    {
        $this->adjustments[] = ConditionAdjustment::fromCondition($condition, $delta, $shippingBucket, $attachedItemId);
    }

    /** @return list<ConditionAdjustment> */
    public function adjustments(): array
    {
        return $this->adjustments;
    }
}
