<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Chip;

use AIArmada\Cashier\Contracts\InvoiceLineItemContract;
use AIArmada\Chip\Data\ProductData;
use AIArmada\CommerceSupport\Support\MoneyFormatter;

/**
 * Wrapper for CHIP invoice line item (product).
 */
class ChipInvoiceLineItem implements InvoiceLineItemContract
{
    public function __construct(
        protected ProductData $product,
        protected int $index = 0
    ) {}

    public function id(): string
    {
        return (string) $this->index;
    }

    public function description(): ?string
    {
        return $this->product->name;
    }

    public function quantity(): int
    {
        return max(1, (int) $this->product->quantity);
    }

    /**
     * Get the unit amount in cents.
     */
    public function rawUnitAmount(): int
    {
        return max(0, $this->product->getPriceInCents() - $this->product->getDiscountInCents());
    }

    public function unitAmount(): string
    {
        return MoneyFormatter::formatMinorWithCode($this->rawUnitAmount(), $this->currency());
    }

    /**
     * Get the total amount in cents.
     */
    public function rawTotal(): int
    {
        return $this->rawUnitAmount() * $this->quantity();
    }

    public function total(): string
    {
        return MoneyFormatter::formatMinorWithCode($this->rawTotal(), $this->currency());
    }

    public function currency(): string
    {
        return $this->product->getCurrency();
    }

    public function isProration(): bool
    {
        return false; // CHIP doesn't have proration concept
    }

    public function priceId(): ?string
    {
        return null;
    }

    /**
     * Convert to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'description' => $this->description(),
            'quantity' => $this->quantity(),
            'unit_amount' => $this->unitAmount(),
            'raw_unit_amount' => $this->rawUnitAmount(),
            'total' => $this->total(),
            'raw_total' => $this->rawTotal(),
            'currency' => $this->currency(),
            'is_proration' => $this->isProration(),
            'price_id' => $this->priceId(),
        ];
    }
}
