<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Concerns;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Billing\SubscriptionBuilder;
use AIArmada\CashierChip\Billing\SubscriptionRecord;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait ManagesSubscriptions
{
    /**
     * Get the model-level generic trial end timestamp, if the billable model supports it.
     */
    private function genericTrialEndsAtValue(): ?CarbonImmutable
    {
        if (! $this->supportsGenericTrialAttribute()) {
            return null;
        }

        $trialEndsAt = $this->getAttribute('trial_ends_at');

        if ($trialEndsAt instanceof CarbonImmutable) {
            return $trialEndsAt;
        }

        if ($trialEndsAt instanceof DateTimeInterface) {
            return CarbonImmutable::instance($trialEndsAt);
        }

        if (is_string($trialEndsAt) && $trialEndsAt !== '') {
            return CarbonImmutable::parse($trialEndsAt);
        }

        return null;
    }

    /**
     * Determine whether the underlying model can safely expose a generic trial attribute.
     */
    private function supportsGenericTrialAttribute(): bool
    {
        return array_key_exists('trial_ends_at', $this->getAttributes())
            || array_key_exists('trial_ends_at', $this->getCasts())
            || $this->hasGetMutator('trial_ends_at')
            || $this->hasAttributeGetMutator('trial_ends_at');
    }

    /**
     * Begin creating a new subscription.
     *
     * @param  string|array<string>  $prices
     */
    public function newSubscription(string $type, string | array $prices = []): SubscriptionBuilder
    {
        return new SubscriptionBuilder($this, $type, $prices);
    }

    public function onTrial(string $type = 'default', ?string $price = null): bool
    {
        if (func_num_args() === 0 && $this->onGenericTrial()) {
            return true;
        }

        $subscription = $this->subscription($type);

        if (! $subscription || ! $subscription->onTrial()) {
            return false;
        }

        return ! $price || $subscription->hasPrice($price);
    }

    public function hasExpiredTrial(string $type = 'default', ?string $price = null): bool
    {
        if (func_num_args() === 0 && $this->hasExpiredGenericTrial()) {
            return true;
        }

        $subscription = $this->subscription($type);

        if (! $subscription || ! $subscription->hasExpiredTrial()) {
            return false;
        }

        return ! $price || $subscription->hasPrice($price);
    }

    /**
     * Determine if the CHIP model is on a "generic" trial at the model level.
     */
    public function onGenericTrial(): bool
    {
        return $this->genericTrialEndsAtValue()?->isFuture() ?? false;
    }

    public function scopeOnGenericTrial(Builder $query): void
    {
        $query->whereNotNull('trial_ends_at')->where('trial_ends_at', '>', CarbonImmutable::now());
    }

    /**
     * Determine if the CHIP model's "generic" trial at the model level has expired.
     */
    public function hasExpiredGenericTrial(): bool
    {
        return $this->genericTrialEndsAtValue()?->isPast() ?? false;
    }

    public function scopeHasExpiredGenericTrial(Builder $query): void
    {
        $query->whereNotNull('trial_ends_at')->where('trial_ends_at', '<', CarbonImmutable::now());
    }

    /**
     * Get the ending date of the trial.
     *
     * @return CarbonImmutable|null
     */
    public function trialEndsAt(string $type = 'default')
    {
        $genericTrialEndsAt = $this->genericTrialEndsAtValue();

        if (func_num_args() === 0 && $genericTrialEndsAt?->isFuture()) {
            return $genericTrialEndsAt;
        }

        if ($subscription = $this->subscription($type)) {
            return $subscription->trialEnd();
        }

        return $genericTrialEndsAt;
    }

    public function subscribed(string $type = 'default', ?string $price = null): bool
    {
        $subscription = $this->subscription($type);

        if (! $subscription || ! $subscription->valid()) {
            return false;
        }

        return ! $price || $subscription->hasPrice($price);
    }

    public function subscription(string $type = 'default'): (Model & SubscriptionRecord) | null
    {
        $subscription = $this->relationLoaded('subscriptions')
            ? $this->subscriptions->where('type', $type)->first()
            : $this->subscriptions()->where('type', $type)->with('items')->first();

        return $subscription instanceof Model && $subscription instanceof SubscriptionRecord ? $subscription : null;
    }

    public function subscriptions(): MorphMany
    {
        return $this->morphMany(Cashier::$subscriptionModel, 'billable')->orderBy('created_at', 'desc');
    }

    public function hasIncompletePayment(string $type = 'default'): bool
    {
        if ($subscription = $this->subscription($type)) {
            return $subscription->hasIncompletePayment();
        }

        return false;
    }

    /**
     * Determine if the CHIP model is actively subscribed to one of the given products.
     *
     * @param  string|array<string>  $products
     */
    public function subscribedToProduct(string | array $products, string $type = 'default'): bool
    {
        $subscription = $this->subscription($type);

        if (! $subscription || ! $subscription->valid()) {
            return false;
        }

        foreach ((array) $products as $product) {
            if ($subscription->hasProduct($product)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the CHIP model is actively subscribed to one of the given prices.
     *
     * @param  string|array<string>  $prices
     */
    public function subscribedToPrice(string | array $prices, string $type = 'default'): bool
    {
        $subscription = $this->subscription($type);

        if (! $subscription || ! $subscription->valid()) {
            return false;
        }

        foreach ((array) $prices as $price) {
            if ($subscription->hasPrice($price)) {
                return true;
            }
        }

        return false;
    }

    public function onProduct(string $product): bool
    {
        $this->loadMissing('subscriptions.items', 'subscriptions.billable');

        return ! is_null($this->subscriptions->first(function (Model $subscription) use ($product) {
            return $subscription instanceof SubscriptionRecord && $subscription->valid() && $subscription->hasProduct($product);
        }));
    }

    public function onPrice(string $price): bool
    {
        $this->loadMissing('subscriptions.items', 'subscriptions.billable');

        return ! is_null($this->subscriptions->first(function (Model $subscription) use ($price) {
            return $subscription instanceof SubscriptionRecord && $subscription->valid() && $subscription->hasPrice($price);
        }));
    }

    /**
     * Get the tax rates to apply to the subscription.
     *
     * @return array<int, string>
     */
    public function taxRates(): array
    {
        return [];
    }

    /**
     * Get the tax rates to apply to individual subscription items.
     *
     * @return array<string, array<int, string>>
     */
    public function priceTaxRates(): array
    {
        return [];
    }
}
