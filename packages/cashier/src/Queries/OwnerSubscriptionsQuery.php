<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Queries;

use AIArmada\Cashier\Support\GatewayDetector;
use AIArmada\Cashier\Support\OwnerScopedQuery;
use AIArmada\Cashier\Support\UnifiedSubscription;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use Illuminate\Support\Collection;
use Laravel\Cashier\Subscription;
use Throwable;

final class OwnerSubscriptionsQuery
{
    public function __construct(private GatewayDetector $detector) {}

    /**
     * List subscriptions for every billable in the current owner scope.
     *
     * @return Collection<int, UnifiedSubscription>
     */
    public function all(int $limit = 100): Collection
    {
        $limit = min(200, max(1, $limit));
        $subscriptions = collect();

        if ($this->detector->isAvailable('stripe') && class_exists(Subscription::class)) {
            $subscriptions = $subscriptions->merge($this->stripe($limit));
        }

        if ($this->detector->isAvailable('chip') && class_exists(CashierChip::class)) {
            $subscriptions = $subscriptions->merge($this->chip($limit));
        }

        return $subscriptions
            ->sortByDesc(fn (UnifiedSubscription $subscription): int => $subscription->createdAt->getTimestamp())
            ->values();
    }

    /** @return Collection<int, UnifiedSubscription> */
    private function stripe(int $limit): Collection
    {
        try {
            $models = OwnerScopedQuery::apply(Subscription::query())
                ->with('items')
                ->limit($limit)
                ->get();
        } catch (Throwable) {
            return collect();
        }

        return $models->map(fn ($model): UnifiedSubscription => UnifiedSubscription::fromStripe($model))->values();
    }

    /** @return Collection<int, UnifiedSubscription> */
    private function chip(int $limit): Collection
    {
        $subscriptionModel = CashierChip::$subscriptionModel;

        try {
            $models = OwnerScopedQuery::apply($subscriptionModel::query())
                ->with('items')
                ->limit($limit)
                ->get();
        } catch (Throwable) {
            return collect();
        }

        return $models->map(fn ($model): UnifiedSubscription => UnifiedSubscription::fromChip($model))->values();
    }
}
