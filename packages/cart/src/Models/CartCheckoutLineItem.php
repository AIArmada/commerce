<?php

declare(strict_types=1);

namespace AIArmada\Cart\Models;

use AIArmada\CommerceSupport\Contracts\Payment\LineItemInterface;
use Akaunting\Money\Money;

/**
 * Checkout view of a cart item.
 *
 * Lines expose their pre-condition unit price and exact line discount so
 * unit_price * quantity - discount reconciles with the line subtotal. When
 * item conditions increase the line total, the unit price rounds up and the
 * odd minor units surface as a discount so the equation still holds with
 * non-negative money. A line with a tax condition reports a zero tax percent
 * (its tax is already baked into the price); an attribute-declared tax rate
 * passes through for the gateway to apply.
 */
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
