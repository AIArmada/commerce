<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Support\Collection;

/**
 * Contract for invoice representations.
 */
interface InvoiceContract extends Arrayable, Jsonable
{
    public function id(): string;

    public function gateway(): string;

    public function number(): ?string;

    public function date(): CarbonInterface;

    public function dueDate(): ?CarbonInterface;

    public function status(): string;

    /**
     * Get the total amount in cents.
     */
    public function rawTotal(): int;

    public function total(): string;

    /**
     * Get the subtotal in cents.
     */
    public function rawSubtotal(): int;

    public function subtotal(): string;

    /**
     * Get the tax amount in cents.
     */
    public function rawTax(): int;

    public function tax(): string;

    public function currency(): string;

    /**
     * Get the invoice line items.
     *
     * @return Collection<int, InvoiceLineItemContract>
     */
    public function items(): Collection;

    public function isPaid(): bool;

    /**
     * Determine if the invoice is open/pending.
     */
    public function isOpen(): bool;

    public function isVoid(): bool;

    public function isDraft(): bool;

    public function customer(): mixed;

    public function customerId(): ?string;

    public function hostedUrl(): ?string;

    public function pdfUrl(): ?string;

    public function asGatewayInvoice(): mixed;
}
