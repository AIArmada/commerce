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

trait MoneyTrait
{
    public function getLineItemId(): string
    {
        return $this->id;
    }

    public function getLineItemName(): string
    {
        return $this->name;
    }

    public function getLineItemDescription(): ?string
    {
        return $this->attributes->get('description');
    }

    public function getLineItemPrice(): Money
    {
        return $this->getPrice();
    }

    public function getLineItemQuantity(): int
    {
        return $this->quantity;
    }

    public function getLineItemTotal(): Money
    {
        return $this->getSubtotal();
    }

    public function getLineItemDiscount(): Money
    {
        return $this->getDiscountAmount();
    }

    public function getLineItemTaxPercent(): float
    {
        foreach ($this->conditions as $condition) {
            if ($condition->getType() === 'tax') {
                $value = $condition->getValue();
                if (is_string($value) && str_contains($value, '%')) {
                    return (float) preg_replace('/[^0-9.\-]/', '', $value);
                }
            }
        }

        $taxPercent = $this->attributes->get('tax_percent') ?? $this->attributes->get('taxPercent');

        return $taxPercent !== null ? (float) $taxPercent : 0.0;
    }

    public function getLineItemSubtotal(): Money
    {
        return $this->getSubtotal();
    }

    public function getLineItemSku(): ?string
    {
        return $this->attributes->get('sku') ?? $this->id;
    }

    public function getLineItemCategory(): ?string
    {
        return $this->attributes->get('category');
    }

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

    public function getRawPrice(): int
    {
        return intdiv($this->getRawSubtotal(), $this->quantity);
    }

    public function getRawPriceWithoutConditions(): int
    {
        return $this->price;
    }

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

    public function getRawSubtotalForQuantity(int $quantity, int $offset = 0): int
    {
        return ItemConditionApplication::subtotalForQuantity($this->getRawSubtotal(), $this->quantity, $quantity, $offset);
    }

    public function getRawSubtotalWithoutConditions(): int
    {
        return $this->price * $this->quantity;
    }

    public function getPrice(): Money
    {
        return $this->moneyFromMinor((int) $this->getRawPrice());
    }

    public function getSubtotal(): Money
    {
        return $this->moneyFromMinor((int) $this->getRawSubtotal());
    }

    public function getDiscountAmount(): Money
    {
        $originalTotal = $this->getRawSubtotalWithoutConditions();
        $discountedTotal = $this->getRawSubtotal();
        $discountAmount = max(0, $originalTotal - $discountedTotal);

        return $this->moneyFromMinor($discountAmount);
    }

    public function getPriceWithoutConditions(): Money
    {
        return $this->moneyFromMinor((int) $this->getRawPriceWithoutConditions());
    }

    public function getSubtotalWithoutConditions(): Money
    {
        return $this->moneyFromMinor((int) $this->getRawSubtotalWithoutConditions());
    }

    public function subtotal(): Money
    {
        return $this->getSubtotal();
    }

    public function total(): Money
    {
        return $this->getSubtotal();
    }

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
