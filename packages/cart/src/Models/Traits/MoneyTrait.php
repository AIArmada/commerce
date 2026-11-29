<?php

declare(strict_types=1);

namespace AIArmada\Cart\Models\Traits;

use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\Enums\ConditionApplication;
use AIArmada\Cart\Conditions\Enums\ConditionScope;
use AIArmada\Cart\Conditions\ItemConditionApplication;
use AIArmada\Cart\Runtime\Conditions\Pipeline\Resolvers\ConditionSelectorMatcher;
use AIArmada\Cart\Support\CartMoney;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use Closure;

/**
 * Provides Money handling for CartItem.
 *
 * This trait implements LineItemInterface methods along with additional
 * money-related calculations for cart items.
 */
trait MoneyTrait
{
    // =========================================================================
    // LineItemInterface Implementation
    // =========================================================================

    /**
     * Get line item unique identifier.
     */
    public function getLineItemId(): string
    {
        return $this->id;
    }

    /**
     * Get line item name for payment gateway.
     */
    public function getLineItemName(): string
    {
        return $this->name;
    }

    /**
     * Get line item description for payment gateway.
     */
    public function getLineItemDescription(): ?string
    {
        return $this->attributes->get('description');
    }

    /**
     * Get line item price (unit price with conditions applied).
     */
    public function getLineItemPrice(): Money
    {
        return $this->getPrice();
    }

    /**
     * Get line item quantity.
     */
    public function getLineItemQuantity(): int
    {
        return $this->quantity;
    }

    /**
     * Get line item total (price × quantity with conditions applied).
     */
    public function getLineItemTotal(): Money
    {
        return $this->getSubtotal();
    }

    /**
     * Get line item discount amount.
     */
    public function getLineItemDiscount(): Money
    {
        return $this->getDiscountAmount();
    }

    /**
     * Get line item tax percentage.
     * Returns 0.0 if no tax is applied at item level.
     */
    public function getLineItemTaxPercent(): float
    {
        // Check conditions for tax percentage
        foreach ($this->conditions as $condition) {
            if ($condition->getType() === 'tax') {
                $value = $condition->getValue();
                // Parse percentage value (e.g., "6%", "+6%")
                if (is_string($value) && str_contains($value, '%')) {
                    return (float) preg_replace('/[^0-9.\-]/', '', $value);
                }
            }
        }

        // Check attributes for tax_percent
        $taxPercent = $this->attributes->get('tax_percent') ?? $this->attributes->get('taxPercent');

        return $taxPercent !== null ? (float) $taxPercent : 0.0;
    }

    /**
     * Get line item subtotal (price × quantity - discount).
     */
    public function getLineItemSubtotal(): Money
    {
        return $this->getSubtotal();
    }

    /**
     * Get line item SKU or identifier.
     */
    public function getLineItemSku(): ?string
    {
        return $this->attributes->get('sku') ?? $this->id;
    }

    /**
     * Get line item category for payment gateway.
     */
    public function getLineItemCategory(): ?string
    {
        return $this->attributes->get('category');
    }

    /**
     * Get line item image URL for payment gateway.
     */
    public function getLineItemImageUrl(): ?string
    {
        return $this->attributes->get('image_url') ?? $this->attributes->get('image');
    }

    /**
     * Get line item metadata for payment gateway.
     *
     * @return array<string, mixed>
     */
    public function getLineItemMetadata(): array
    {
        return [
            'cart_item_id' => $this->id,
            'attributes' => $this->attributes->toArray(),
        ];
    }

    // =========================================================================
    // Raw Price Methods (internal use - all values in cents)
    // =========================================================================

    /**
     * Get the rounded-down effective unit price in minor units.
     * Use getRawSubtotal() for exact line totals.
     */
    public function getRawPrice(): int
    {
        return intdiv($this->getRawSubtotal(), $this->quantity);
    }

    /**
     * Get raw price in cents without conditions applied.
     */
    public function getRawPriceWithoutConditions(): int
    {
        return $this->price;
    }

    /**
     * Get raw subtotal in cents (price × quantity) with conditions applied.
     */
    public function getRawSubtotal(): int
    {
        return $this->calculateRawSubtotal();
    }

    /** @param (Closure(CartCondition, int): void)|null $onAdjustment */
    public function calculateRawSubtotal(?Closure $onAdjustment = null): int
    {
        $subtotal = $this->getRawSubtotalWithoutConditions();
        $matcher = new ConditionSelectorMatcher;

        foreach ($this->conditions->sortByOrder() as $condition) {
            $target = $condition->getTargetDefinition();

            if (! $matcher->matches($this, $target->selector, $subtotal)) {
                continue;
            }

            $nextSubtotal = $target->application === ConditionApplication::PER_UNIT || $target->scope === ConditionScope::CART
                ? ItemConditionApplication::perUnit($condition, $subtotal, $this->quantity)
                : $condition->apply($subtotal);

            $onAdjustment?->__invoke($condition, $nextSubtotal - $subtotal);
            $subtotal = $nextSubtotal;
        }

        return $subtotal;
    }

    /**
     * Get exact allocated raw subtotal in cents (with conditions applied) for a quantity slice.
     */
    public function getRawSubtotalForQuantity(int $quantity, int $offset = 0): int
    {
        return ItemConditionApplication::subtotalForQuantity($this->getRawSubtotal(), $this->quantity, $quantity, $offset);
    }

    /**
     * Get raw subtotal in cents without conditions applied.
     */
    public function getRawSubtotalWithoutConditions(): int
    {
        return $this->price * $this->quantity;
    }

    /**
     * Get price as Laravel Money object - with conditions applied
     */
    public function getPrice(): Money
    {
        return $this->moneyFromMinor((int) $this->getRawPrice());
    }

    /**
     * Get subtotal as Laravel Money object - with conditions applied
     */
    public function getSubtotal(): Money
    {
        return $this->moneyFromMinor((int) $this->getRawSubtotal());
    }

    /**
     * Calculate discount amount as Money object
     */
    public function getDiscountAmount(): Money
    {
        $originalTotal = $this->getRawSubtotalWithoutConditions();
        $discountedTotal = $this->getRawSubtotal();
        $discountAmount = max(0, $originalTotal - $discountedTotal);

        return $this->moneyFromMinor($discountAmount);
    }

    /**
     * Get price without conditions as Money object
     */
    public function getPriceWithoutConditions(): Money
    {
        return $this->moneyFromMinor((int) $this->getRawPriceWithoutConditions());
    }

    /**
     * Get subtotal without conditions as Money object
     */
    public function getSubtotalWithoutConditions(): Money
    {
        return $this->moneyFromMinor((int) $this->getRawSubtotalWithoutConditions());
    }

    /**
     * Alias for getSubtotal()
     */
    public function subtotal(): Money
    {
        return $this->getSubtotal();
    }

    /**
     * Alias for getSubtotal()
     */
    public function total(): Money
    {
        return $this->getSubtotal();
    }

    /**
     * Alias for getDiscountAmount()
     */
    public function discountAmount(): Money
    {
        return $this->getDiscountAmount();
    }

    private function moneyFromMinor(int $amount): Money
    {
        return new Money(
            $amount,
            new Currency(CartMoney::currency()),
            false,
        );
    }
}
