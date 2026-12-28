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
        return $this->moneyFromMinor($this->unitPriceMinor());
    }

    public function getLineItemQuantity(): int
    {
        return $this->item->getLineItemQuantity();
    }

    public function getLineItemDiscount(): Money
    {
        $discount = $this->unitPriceMinor() * $this->item->quantity - $this->item->getRawSubtotal();

        return $this->moneyFromMinor(max(0, $discount));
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

    private function unitPriceMinor(): int
    {
        $baseTotal = $this->item->getRawSubtotalWithoutConditions();
        $lineTotal = $this->item->getRawSubtotal();

        if ($lineTotal <= $baseTotal) {
            return $this->item->getRawPriceWithoutConditions();
        }

        return intdiv($lineTotal + $this->item->quantity - 1, $this->item->quantity);
    }

    private function moneyFromMinor(int $amount): Money
    {
        return new Money($amount, $this->item->getLineItemPrice()->getCurrency(), false);
    }
}
