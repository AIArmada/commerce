<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

/**
 * Contract for payment representations.
 */
interface PaymentContract
{
    public function id(): string;

    public function gateway(): string;

    /**
     * Get the raw amount in cents.
     */
    public function rawAmount(): int;

    public function amount(): string;

    public function currency(): string;

    public function status(): string;

    /**
     * Get structured metadata associated with the payment.
     *
     * @return array<string, mixed>
     */
    public function metadata(): array;

    public function errorCode(): ?string;

    public function isPending(): bool;

    public function isSucceeded(): bool;

    public function isFailed(): bool;

    public function isCanceled(): bool;

    public function isRefunded(): bool;

    /**
     * Determine if the payment requires action (e.g., 3DS).
     */
    public function requiresAction(): bool;

    public function requiresRedirect(): bool;

    /**
     * Get the redirect URL if action is required.
     */
    public function redirectUrl(): ?string;

    public function receiptUrl(): ?string;

    /**
     * Validate the payment (throws on failure).
     */
    public function validate(): self;

    public function asGatewayPayment(): mixed;

    /** @return array<string, mixed> */
    public function toArray(): array;

    public function toJson(int $options = 0): string;
}
