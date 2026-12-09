<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Stripe;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Contracts\SubscriptionItemContract;
use AIArmada\Cashier\Support\ActionGuard;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Laravel\Cashier\Subscription;
use Laravel\Cashier\SubscriptionItem;

class StripeSubscription implements SubscriptionContract
{
    protected Subscription $subscription;

    public function __construct(mixed $subscription)
    {
        if (! $subscription instanceof Subscription) {
            throw new InvalidArgumentException('StripeSubscription expects an instance of ' . Subscription::class);
        }

        $this->subscription = $subscription;
    }

    public function id(): string
    {
        return (string) $this->subscription->id;
    }

    public function gatewayId(): string
    {
        return (string) $this->subscription->getAttribute('stripe_id');
    }

    public function gateway(): string
    {
        return 'stripe';
    }

    public function type(): string
    {
        return (string) $this->subscription->getAttribute('type');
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
        return $this->subscription->canceled();
    }

    public function ended(): bool
    {
        return $this->subscription->ended();
    }

    public function onGracePeriod(): bool
    {
        return $this->subscription->onGracePeriod();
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

    public function trialEndsAt(): ?CarbonImmutable
    {
        $trialEndsAt = $this->subscription->getAttribute('trial_ends_at');

        return $trialEndsAt instanceof CarbonInterface ? CarbonImmutable::createFromInterface($trialEndsAt) : null;
    }

    public function endsAt(): ?CarbonImmutable
    {
        $endsAt = $this->subscription->getAttribute('ends_at');

        return $endsAt instanceof CarbonInterface ? CarbonImmutable::createFromInterface($endsAt) : null;
    }

    public function currentPeriodStart(): ?CarbonImmutable
    {
        return self::immutable($this->subscription->currentPeriodStart());
    }

    public function currentPeriodEnd(): ?CarbonImmutable
    {
        return self::immutable($this->subscription->currentPeriodEnd());
    }

    /**
     * Get the subscription items.
     *
     * @return list<SubscriptionItemContract>
     */
    public function items(): array
    {
        $items = $this->subscription->items
            ->filter(fn ($item) => $item instanceof SubscriptionItem)
            ->map(fn (SubscriptionItem $item): SubscriptionItemContract => new StripeSubscriptionItem($item))
            ->values();

        /** @var Collection<int, SubscriptionItemContract> $items */
        return array_values($items->all());
    }

    public function owner(): BillableContract
    {
        /** @var BillableContract */
        return $this->subscription->owner;
    }

    public function quantity(): ?int
    {
        $quantity = $this->subscription->getAttribute('quantity');

        return is_int($quantity) ? $quantity : null;
    }

    public function hasPrice(string $price): bool
    {
        return $this->subscription->hasPrice($price);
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

    public function cancelNowAndInvoice(): static
    {
        $this->assertOwnerInScope();
        $this->subscription->cancelNowAndInvoice();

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

    private function assertOwnerInScope(): void
    {
        $owner = $this->subscription->owner;

        if (! $owner instanceof BillableContract) {
            throw new AuthorizationException('Subscription has no owner to authorize.');
        }

        ActionGuard::assertBillableInScope($owner);
    }

    public function asGatewaySubscription(): Subscription
    {
        return $this->subscription;
    }

    /**
     * Convert to array.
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
        ];
    }

    public function toJson(int $options = 0): string
    {
        return json_encode($this->toArray(), $options | JSON_THROW_ON_ERROR);
    }

    private static function immutable(mixed $date): ?CarbonImmutable
    {
        return $date instanceof CarbonInterface ? CarbonImmutable::createFromInterface($date) : null;
    }
}
