<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Support\Collection;

/**
 * Contract for subscription wrappers.
 *
 * This contract defines the interface for subscription wrappers that adapt
 * underlying gateway subscriptions (Laravel Cashier, CashierChip) to a
 * unified interface.
 *
 * @extends Arrayable<string, mixed>
 */
interface SubscriptionContract extends Arrayable, Jsonable
{
    /**
     * Get the subscription ID (local database ID).
     */
    public function id(): string;

    public function gateway(): string;

    /**
     * Get the subscription's gateway ID (e.g., Stripe subscription ID).
     */
    public function gatewayId(): string;

    public function type(): string;

    public function active(): bool;

    /**
     * Determine if the subscription is valid (active or on grace period).
     */
    public function valid(): bool;

    public function onTrial(): bool;

    public function hasExpiredTrial(): bool;

    public function canceled(): bool;

    public function onGracePeriod(): bool;

    public function ended(): bool;

    public function recurring(): bool;

    public function pastDue(): bool;

    public function incomplete(): bool;

    public function hasIncompletePayment(): bool;

    public function hasPrice(string $price): bool;

    public function trialEndsAt(): ?CarbonInterface;

    public function endsAt(): ?CarbonInterface;

    public function currentPeriodStart(): ?CarbonInterface;

    public function currentPeriodEnd(): ?CarbonInterface;

    public function quantity(): ?int;

    /**
     * Get the subscription items.
     *
     * @return Collection<int, SubscriptionItemContract>
     */
    public function items(): Collection;

    public function owner(): BillableContract;

    /**
     * Cancel the subscription at period end.
     */
    public function cancel(): static;

    public function cancelNow(): static;

    public function cancelNowAndInvoice(): static;

    public function resume(): static;

    /**
     * Swap to a new price.
     *
     * @param  string|array<string>  $prices
     * @param  array<string, mixed>  $options
     */
    public function swap(string | array $prices, array $options = []): static;

    public function updateQuantity(int $quantity, ?string $price = null): static;

    public function incrementQuantity(int $count = 1, ?string $price = null): static;

    public function decrementQuantity(int $count = 1, ?string $price = null): static;

    public function asGatewaySubscription(): mixed;
}
