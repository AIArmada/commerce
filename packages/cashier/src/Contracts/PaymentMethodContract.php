<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

/**
 * Contract for payment method representations.
 *
 * @property-read string $id The payment method ID (via id() method)
 */
interface PaymentMethodContract
{
    public function id(): string;

    public function gateway(): string;

    /**
     * Get the payment method type (card, bank, etc.).
     */
    public function type(): string;

    public function brand(): ?string;

    public function lastFour(): ?string;

    public function expirationMonth(): ?int;

    public function expirationYear(): ?int;

    public function isDefault(): bool;

    public function delete(): void;

    public function makeDefault(): void;

    /**
     * Get the owner of this payment method.
     */
    public function owner(): mixed;

    public function asGatewayPaymentMethod(): mixed;

    /** @return array<string, mixed> */
    public function toArray(): array;

    public function toJson(int $options = 0): string;
}
