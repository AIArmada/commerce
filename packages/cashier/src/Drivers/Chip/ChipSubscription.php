<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Chip;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Contracts\SubscriptionItemContract;
use AIArmada\Cashier\Support\ActionGuard;
use AIArmada\Cashier\Support\PaymentOperationLimiter;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Wrapper for CHIP subscription.
 *
 * This class wraps a CashierChip Subscription model and adapts it
 * to the unified SubscriptionContract interface.
 */
class ChipSubscription implements SubscriptionContract
{
    protected Subscription $subscription;

    /**
     * Create a new CHIP subscription wrapper.
     */
    public function __construct(mixed $subscription)
    {
        if (! $subscription instanceof Subscription) {
            throw new InvalidArgumentException('ChipSubscription expects an instance of ' . Subscription::class);
        }

        $this->subscription = $subscription;
    }

    /**
     * Get the subscription ID.
     */
    public function id(): string
    {
        return (string) $this->subscription->id;
    }

    /**
     * Get the gateway subscription ID.
     * Note: CHIP subscriptions are managed locally, not on the gateway.
     */
    public function gatewayId(): string
    {
        return $this->subscription->chip_id ?? (string) $this->subscription->id;
    }

    /**
     * Get the gateway name.
     */
    public function gateway(): string
    {
        return 'chip';
    }

    /**
     * Get the subscription type.
     */
    public function type(): string
    {
        return $this->subscription->type;
    }

    /**
     * Determine if the subscription is valid.
     */
    public function valid(): bool
    {
        return $this->subscription->valid();
    }

    /**
     * Determine if the subscription is active.
     */
    public function active(): bool
    {
        return $this->subscription->active();
    }

    /**
     * Determine if the subscription is on trial.
     */
    public function onTrial(): bool
    {
        return $this->subscription->onTrial();
    }

    /**
     * Determine if the subscription's trial has expired.
     */
    public function hasExpiredTrial(): bool
    {
        return $this->subscription->hasExpiredTrial();
    }

    /**
     * Determine if the subscription is canceled.
     */
    public function canceled(): bool
    {
        return $this->subscription->ends_at !== null;
    }

    /**
     * Determine if the subscription has ended.
     */
    public function ended(): bool
    {
        return $this->subscription->ended();
    }

    /**
     * Determine if the subscription is on grace period.
     */
    public function onGracePeriod(): bool
    {
        $endsAt = $this->subscription->ends_at;

        return $endsAt !== null && $endsAt->isFuture();
    }

    /**
     * Determine if the subscription is recurring.
     */
    public function recurring(): bool
    {
        return $this->subscription->recurring();
    }

    /**
     * Determine if the subscription is past due.
     */
    public function pastDue(): bool
    {
        return $this->subscription->pastDue();
    }

    /**
     * Determine if the subscription is incomplete.
     */
    public function incomplete(): bool
    {
        return $this->subscription->incomplete();
    }

    /**
     * Determine if the subscription has an incomplete payment.
     */
    public function hasIncompletePayment(): bool
    {
        return $this->subscription->hasIncompletePayment();
    }

    /**
     * Get the trial end date.
     */
    public function trialEndsAt(): ?CarbonInterface
    {
        return $this->subscription->trial_ends_at;
    }

    /**
     * Get the subscription end date.
     */
    public function endsAt(): ?CarbonInterface
    {
        return $this->subscription->ends_at;
    }

    /**
     * Get the current period start.
     */
    public function currentPeriodStart(): ?CarbonInterface
    {
        return $this->subscription->currentPeriodStart();
    }

    /**
     * Get the current period end.
     */
    public function currentPeriodEnd(): ?CarbonInterface
    {
        return $this->subscription->currentPeriodEnd();
    }

    /**
     * Get the next billing date.
     */
    public function nextBillingAt(): ?CarbonInterface
    {
        return $this->subscription->next_billing_at;
    }

    /**
     * Get the subscription items.
     *
     * @return Collection<int, SubscriptionItemContract>
     */
    public function items(): Collection
    {
        /** @var Collection<int, SubscriptionItemContract> $items */
        $items = $this->subscription->items->map(fn ($item) => new ChipSubscriptionItem($item));

        return $items;
    }

    /**
     * Get the owner of the subscription.
     */
    public function owner(): BillableContract
    {
        /** @var BillableContract */
        return $this->subscription->billable;
    }

    /**
     * Get the quantity.
     */
    public function quantity(): ?int
    {
        return $this->subscription->quantity;
    }

    /**
     * Determine if the subscription has a specific price.
     */
    public function hasPrice(string $price): bool
    {
        return $this->subscription->hasPrice($price);
    }

    /**
     * Get the recurring token.
     */
    public function recurringToken(): ?string
    {
        return $this->subscription->recurringToken();
    }

    /**
     * Cancel the subscription.
     */
    public function cancel(): static
    {
        $this->assertOwnerInScope();
        $this->subscription->cancel();

        return $this;
    }

    /**
     * Cancel the subscription immediately.
     */
    public function cancelNow(): static
    {
        $this->assertOwnerInScope();
        $this->subscription->cancelNow();

        return $this;
    }

    /**
     * Cancel the subscription immediately and invoice.
     * Note: For CHIP, this is the same as cancelNow.
     */
    public function cancelNowAndInvoice(): static
    {
        $this->assertOwnerInScope();
        $this->subscription->cancelNow();

        return $this;
    }

    /**
     * Resume the subscription.
     */
    public function resume(): static
    {
        $this->assertOwnerInScope();
        $this->subscription->resume();

        return $this;
    }

    /**
     * Swap to a new price.
     *
     * @param  array<string, mixed>  $options
     */
    public function swap(string | array $prices, array $options = []): static
    {
        $this->assertOwnerInScope();
        $this->subscription->swap($prices, $options);

        return $this;
    }

    /**
     * Update the quantity.
     */
    public function updateQuantity(int $quantity, ?string $price = null): static
    {
        $this->assertOwnerInScope();
        $this->subscription->updateQuantity($quantity, $price);

        return $this;
    }

    /**
     * Increment the quantity.
     */
    public function incrementQuantity(int $count = 1, ?string $price = null): static
    {
        $this->assertOwnerInScope();
        $this->subscription->incrementQuantity($count, $price);

        return $this;
    }

    /**
     * Decrement the quantity.
     */
    public function decrementQuantity(int $count = 1, ?string $price = null): static
    {
        $this->assertOwnerInScope();
        $this->subscription->decrementQuantity($count, $price);

        return $this;
    }

    /**
     * Charge the subscription.
     */
    public function charge(?int $amount = null): mixed
    {
        ActionGuard::optionalBoundedAmount($amount, 'subscription charge amount');
        $billable = $this->assertOwnerInScope();

        return PaymentOperationLimiter::run(
            $this->gateway(),
            'charge_subscription',
            $billable,
            function () use ($amount, $billable): mixed {
                ActionGuard::assertBillableInScope($billable);

                return $this->subscription->charge($amount);
            },
        );
    }

    private function assertOwnerInScope(): BillableContract
    {
        $owner = $this->subscription->billable;

        if (! $owner instanceof BillableContract) {
            throw new AuthorizationException('Subscription has no owner to authorize.');
        }

        ActionGuard::assertBillableInScope($owner);

        return $owner;
    }

    /**
     * Get the underlying subscription model.
     */
    public function asGatewaySubscription(): Subscription
    {
        return $this->subscription;
    }

    /**
     * Convert to array.
     *
     * The recurring token is a reusable payment credential: it is exposed
     * only via recurringToken(), never via serialization.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'gateway_id' => $this->gatewayId(),
            'gateway' => $this->gateway(),
            'type' => $this->type(),
            'quantity' => $this->quantity(),
            'valid' => $this->valid(),
            'active' => $this->active(),
            'on_trial' => $this->onTrial(),
            'canceled' => $this->canceled(),
            'ended' => $this->ended(),
            'on_grace_period' => $this->onGracePeriod(),
            'trial_ends_at' => $this->trialEndsAt()?->toIso8601String(),
            'ends_at' => $this->endsAt()?->toIso8601String(),
            'next_billing_at' => $this->nextBillingAt()?->toIso8601String(),
        ];
    }

    /**
     * Convert to JSON.
     */
    public function toJson($options = 0): string
    {
        return json_encode($this->toArray(), $options);
    }
}
