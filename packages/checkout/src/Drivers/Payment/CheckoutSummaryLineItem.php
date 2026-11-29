<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers\Payment;

use AIArmada\CommerceSupport\Contracts\Payment\LineItemInterface;
use Akaunting\Money\Money;

final readonly class CheckoutSummaryLineItem implements LineItemInterface
{
    public function __construct(
        private string $id,
        private string $name,
        private Money $price,
    ) {}

    public function getLineItemId(): string
    {
        return $this->id;
    }

    public function getLineItemName(): string
    {
        return $this->name;
    }

    public function getLineItemPrice(): Money
    {
        return $this->price;
    }

    public function getLineItemQuantity(): int | float
    {
        return 1;
    }

    public function getLineItemDiscount(): Money
    {
        return new Money(0, $this->price->getCurrency());
    }

    public function getLineItemTaxPercent(): float
    {
        return 0.0;
    }

    public function getLineItemSubtotal(): Money
    {
        return $this->price;
    }

    public function getLineItemCategory(): ?string
    {
        return null;
    }

    public function getLineItemMetadata(): array
    {
        return [];
    }
}
