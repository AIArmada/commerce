<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

/**
 * Contract for invoice line items.
 */
interface InvoiceLineItemContract
{
    public function id(): string;

    public function description(): ?string;

    public function quantity(): int;

    /**
     * Get the unit amount in cents.
     */
    public function rawUnitAmount(): int;

    public function unitAmount(): string;

    /**
     * Get the total amount in cents.
     */
    public function rawTotal(): int;

    public function total(): string;

    public function currency(): string;

    public function isProration(): bool;

    public function priceId(): ?string;

    /** @return array<string, mixed> */
    public function toArray(): array;
}
