<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

use Carbon\CarbonImmutable;

/**
 * Contract for invoice representations.
 */
interface InvoiceContract
{
    public function id(): string;

    public function gateway(): string;

    public function number(): ?string;

    public function date(): CarbonImmutable;

    public function dueDate(): ?CarbonImmutable;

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
     * @return list<InvoiceLineItemContract>
     */
    public function items(): array;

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

    /** @return array<string, mixed> */
    public function toArray(): array;

    public function toJson(int $options = 0): string;
}
