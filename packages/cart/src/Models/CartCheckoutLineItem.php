<?php

declare(strict_types=1);

namespace AIArmada\Cart\Models;

use AIArmada\CommerceSupport\Contracts\Payment\LineItemInterface;
use Akaunting\Money\Money;

final readonly class CartCheckoutLineItem implements LineItemInterface
{
    public function __construct(private CartItem $item) {}

    public function getLineItemId(): string
    {
        return $this->item->getLineItemId();
    }

    public function getLineItemName(): string
    {
        return $this->item->getLineItemName();
    }

    public function getLineItemPrice(): Money
    {
        return $this->item->getLineItemPrice();
    }

    public function getLineItemQuantity(): int
    {
        return $this->item->getLineItemQuantity();
    }

    public function getLineItemDiscount(): Money
    {
        return new Money(0, $this->item->getLineItemPrice()->getCurrency(), false);
    }

    public function getLineItemTaxPercent(): float
    {
        foreach ($this->item->getConditions() as $condition) {
            if ($condition->getType() === 'tax') {
                return 0.0;
            }
        }

        return $this->item->getLineItemTaxPercent();
    }

    public function getLineItemSubtotal(): Money
    {
        return $this->item->getSubtotal();
    }

    public function getLineItemCategory(): ?string
    {
        return $this->item->getLineItemCategory();
    }

    /**
     * @return array<string, mixed>
     */
    public function getLineItemMetadata(): array
    {
        return $this->item->getLineItemMetadata();
    }
}
