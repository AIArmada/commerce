<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Invoice;

use AIArmada\Chip\Data\ProductData;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
class InvoiceLineItem implements Arrayable, Jsonable, JsonSerializable
{
    protected Invoice $invoice;

    protected ProductData $product;

    protected int $index;

    public function __construct(Invoice $invoice, ProductData $product, int $index = 0)
    {
        $this->invoice = $invoice;
        $this->product = $product;
        $this->index = $index;
    }

    public function id(): string
    {
        return "line_{$this->index}";
    }

    public function description(): string
    {
        return $this->product->name;
    }

    public function quantity(): int
    {
        return (int) $this->product->quantity;
    }

    /**
     * Get the unit price in cents.
     */
    public function unitPrice(): int
    {
        return $this->product->getPriceInCents();
    }

    public function unitPriceFormatted(): string
    {
        return $this->formatAmount($this->unitPrice());
    }

    /**
     * Get the total amount in cents.
     */
    public function total(): int
    {
        return $this->unitPrice() * $this->quantity();
    }

    public function totalFormatted(): string
    {
        return $this->formatAmount($this->total());
    }

    public function currency(): string
    {
        return $this->invoice->currency();
    }

    public function asChipProduct(): ProductData
    {
        return $this->product;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'description' => $this->description(),
            'quantity' => $this->quantity(),
            'unit_price' => $this->unitPriceFormatted(),
            'total' => $this->totalFormatted(),
        ];
    }

    /**
     * @param  int  $options
     */
    public function toJson($options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    protected function formatAmount(int $amount): string
    {
        return MoneyFormatter::formatMinor($amount, $this->currency());
    }
}
