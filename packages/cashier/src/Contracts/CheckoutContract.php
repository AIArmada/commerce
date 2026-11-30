<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

/**
 * Contract for checkout sessions.
 */
interface CheckoutContract
{
    public function id(): string;

    public function gateway(): string;

    public function url(): string;

    public function successUrl(): string;

    public function cancelUrl(): string;

    public function status(): string;

    public function paymentStatus(): string;

    public function isComplete(): bool;

    public function isSuccessful(): bool;

    public function isPending(): bool;

    public function isExpired(): bool;

    /**
     * Get the total amount in cents.
     */
    public function rawTotal(): int;

    public function total(): string;

    public function currency(): string;

    public function customer(): ?CustomerContract;

    public function asGatewayCheckout(): mixed;
}
