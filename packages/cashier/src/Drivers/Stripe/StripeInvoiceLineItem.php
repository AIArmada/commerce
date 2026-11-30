<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Stripe;

use AIArmada\Cashier\Contracts\InvoiceLineItemContract;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Stripe\InvoiceLineItem;
use Stripe\Price;
use UnexpectedValueException;

/**
 * Wrapper for Stripe invoice line item.
 */
class StripeInvoiceLineItem implements InvoiceLineItemContract
{
    public function __construct(
        protected InvoiceLineItem $item
    ) {}

    public function id(): string
    {
        return $this->item->id ?? throw new UnexpectedValueException('Stripe invoice line item has no ID.');
    }

    public function description(): ?string
    {
        $description = $this->item->offsetGet('description');

        return is_string($description) ? $description : null;
    }

    public function quantity(): int
    {
        return $this->item->quantity ?? 1;
    }

    /**
     * Get the unit amount in cents.
     */
    public function rawUnitAmount(): int
    {
        return $this->item->unit_amount_excluding_tax ?? $this->rawTotal();
    }

    public function unitAmount(): string
    {
        return $this->formatAmount($this->rawUnitAmount());
    }

    /**
     * Get the total amount in cents.
     */
    public function rawTotal(): int
    {
        $amount = $this->item->offsetGet('amount');
        if (! is_int($amount)) {
            throw new UnexpectedValueException('Stripe invoice line item has no integer amount.');
        }

        return $amount;
    }

    public function total(): string
    {
        return $this->formatAmount($this->rawTotal());
    }

    public function currency(): string
    {
        $currency = $this->item->offsetGet('currency');
        if (! is_string($currency) || $currency === '') {
            throw new UnexpectedValueException('Stripe invoice line item has no currency.');
        }

        return mb_strtoupper($currency);
    }

    public function isProration(): bool
    {
        return $this->item->proration ?? false;
    }

    public function priceId(): ?string
    {
        $pricing = $this->item->offsetGet('pricing');

        if (is_object($pricing) && isset($pricing->price_id) && is_string($pricing->price_id)) {
            return $pricing->price_id;
        }

        $priceDetails = $this->item->offsetGet('price_details');

        if (is_object($priceDetails) && isset($priceDetails->price) && is_string($priceDetails->price)) {
            return $priceDetails->price;
        }

        $price = $this->item->offsetGet('price');

        if ($price instanceof Price) {
            return $price->id;
        }

        if (is_object($price) && isset($price->id) && is_string($price->id)) {
            return $price->id;
        }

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

    protected function formatAmount(int $amount): string
    {
        return MoneyFormatter::formatMinorWithCode($amount, $this->currency());
    }
}
