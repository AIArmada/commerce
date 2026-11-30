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

    public function __construct(mixed $subscription)
    {
        if (! $subscription instanceof Subscription) {
            throw new InvalidArgumentException('ChipSubscription expects an instance of ' . Subscription::class);
        }

        $this->subscription = $subscription;
    }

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

    public function gateway(): string
    {
        return 'chip';
    }

    public function type(): string
    {
        return $this->subscription->type;
    }

    public function valid(): bool
    {
        return $this->subscription->valid();
    }

    public function active(): bool
    {
        return $this->subscription->active();
    }

    public function onTrial(): bool
    {
        return $this->subscription->onTrial();
    }

    public function hasExpiredTrial(): bool
    {
        return $this->subscription->hasExpiredTrial();
    }

    public function canceled(): bool
    {
        return $this->subscription->ends_at !== null;
    }

    public function ended(): bool
    {
        return $this->subscription->ended();
    }

    public function onGracePeriod(): bool
    {
        $endsAt = $this->subscription->ends_at;

        return $endsAt !== null && $endsAt->isFuture();
    }

    public function recurring(): bool
    {
        return $this->subscription->recurring();
    }

    public function pastDue(): bool
    {
        return $this->subscription->pastDue();
    }

    public function incomplete(): bool
    {
        return $this->subscription->incomplete();
    }

    public function hasIncompletePayment(): bool
    {
        return $this->subscription->hasIncompletePayment();
    }

    public function trialEndsAt(): ?CarbonInterface
    {
        return $this->subscription->trial_ends_at;
    }

    public function endsAt(): ?CarbonInterface
    {
        return $this->subscription->ends_at;
    }

    public function currentPeriodStart(): ?CarbonInterface
    {
        return $this->subscription->currentPeriodStart();
    }

    public function currentPeriodEnd(): ?CarbonInterface
    {
        return $this->subscription->currentPeriodEnd();
    }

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

    public function owner(): BillableContract
    {
        /** @var BillableContract */
        return $this->subscription->billable;
    }

    public function quantity(): ?int
    {
        return $this->subscription->quantity;
    }

    public function hasPrice(string $price): bool
    {
        return $this->subscription->hasPrice($price);
    }

    public function recurringToken(): ?string
    {
        return $this->subscription->recurringToken();
    }

    public function cancel(): static
    {
        $this->assertOwnerInScope();
        $this->subscription->cancel();

        return $this;
    }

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

    public function updateQuantity(int $quantity, ?string $price = null): static
    {
        $this->assertOwnerInScope();
        $this->subscription->updateQuantity($quantity, $price);

        return $this;
    }

    public function incrementQuantity(int $count = 1, ?string $price = null): static
    {
        $this->assertOwnerInScope();
        $this->subscription->incrementQuantity($count, $price);

        return $this;
    }

    public function decrementQuantity(int $count = 1, ?string $price = null): static
    {
        $this->assertOwnerInScope();
        $this->subscription->decrementQuantity($count, $price);

        return $this;
    }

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

    public function toJson($options = 0): string
    {
        return json_encode($this->toArray(), $options | JSON_THROW_ON_ERROR);
    }
}
