<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

use Illuminate\Contracts\Support\Arrayable;

/**
 * Contract for subscription item wrappers.
 *
 * This contract defines the interface for subscription item wrappers that adapt
 * underlying gateway subscription items to a unified interface.
 *
 * @extends Arrayable<string, mixed>
 */
interface SubscriptionItemContract extends Arrayable
{
    /**
     * Get the item's local ID.
     */
    public function id(): string;

    public function gatewayId(): string;

    public function gateway(): string;

    public function priceId(): ?string;

    public function productId(): ?string;

    public function quantity(): ?int;

    public function updateQuantity(int $quantity): static;

    public function incrementQuantity(int $count = 1): static;

    public function decrementQuantity(int $count = 1): static;

    /**
     * Swap to a new price.
     *
     * @param  array<string, mixed>  $options
     */
    public function swap(string $price, array $options = []): static;

    public function asGatewayItem(): mixed;
}
