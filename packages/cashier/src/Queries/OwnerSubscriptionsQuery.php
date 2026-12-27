<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Queries;

use AIArmada\Cashier\Policies\SubscriptionPolicy;
use AIArmada\Cashier\Support\GatewayDetector;
use AIArmada\Cashier\Support\OwnerScopedQuery;
use AIArmada\Cashier\Support\UnifiedSubscription;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Laravel\Cashier\Cashier as StripeCashier;
use Laravel\Cashier\Subscription;
use Throwable;

final class OwnerSubscriptionsQuery
{
    /**
     * The newest subscriptions are read before the list limit is applied.
     *
     * With the default self-only policy the query is already constrained to
     * the actor, so older rows cannot be starved by newer rows from other
     * billables. A host policy that grants wider access scans at most the
     * configured number of newest rows per gateway before applying the policy;
     * that bound is intentional and finite.
     */
    public const DEFAULT_SCAN_LIMIT = 500;

    public function __construct(private GatewayDetector $detector) {}

    /**
     * List subscriptions for every billable in the current owner scope.
     *
     * @return Collection<int, UnifiedSubscription>
     */
    public function all(int $limit = 100, ?Model $actor = null, int $scanLimit = self::DEFAULT_SCAN_LIMIT): Collection
    {
        $limit = min(200, max(1, $limit));
        $scanLimit = min(2000, max($limit, $scanLimit));
        $subscriptions = collect();
        $policy = $actor instanceof Model ? app(SubscriptionPolicy::class) : null;

        $selfOnlyActor = $policy !== null && $policy::class === SubscriptionPolicy::class
            ? $actor
            : null;

        if ($this->detector->isAvailable('stripe') && class_exists(Subscription::class)) {
            $subscriptions = $subscriptions->merge($this->stripe($scanLimit, $selfOnlyActor));
        }

        if ($this->detector->isAvailable('chip') && \class_exists(CashierChip::class)) {
            $subscriptions = $subscriptions->merge($this->chip($scanLimit, $selfOnlyActor));
        }

        if ($policy !== null) {
            $subscriptions = $subscriptions->filter(
                fn (UnifiedSubscription $subscription): bool => $policy->view($actor, $subscription->original)
            );
        }

        return $subscriptions
            ->sort(static function (UnifiedSubscription $left, UnifiedSubscription $right): int {
                $byCreatedAt = $right->createdAt->getTimestamp() <=> $left->createdAt->getTimestamp();

                return $byCreatedAt !== 0
                    ? $byCreatedAt
                    : strcmp($right->gateway . ':' . $right->id, $left->gateway . ':' . $left->id);
            })
            ->take($limit)
            ->values();
    }

    /** @return Collection<int, UnifiedSubscription> */
    private function stripe(int $scanLimit, ?Model $selfOnlyActor): Collection
    {
        $subscriptionModel = StripeCashier::$subscriptionModel;

        if (! class_exists($subscriptionModel) || ! class_exists(Subscription::class) || ! is_subclass_of($subscriptionModel, Model::class)) {
            return collect();
        }

        /** @var class-string<Model> $subscriptionModel */
        $model = new $subscriptionModel;

        if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            return collect();
        }

        try {
            /** @var Builder<Model> $query */
            $query = OwnerScopedQuery::apply($model->newQuery())
                ->with('items')
                ->orderByDesc('created_at')
                ->orderByDesc($model->getKeyName());

            $this->constrainToBillable($query, $selfOnlyActor);
            $models = $query->limit($scanLimit)->get();
        } catch (Throwable) {
            return collect();
        }

        return $models->map(fn ($model): UnifiedSubscription => UnifiedSubscription::fromStripe($model))->values();
    }

    /** @return Collection<int, UnifiedSubscription> */
    private function chip(int $scanLimit, ?Model $selfOnlyActor): Collection
    {
        $subscriptionModel = CashierChip::$subscriptionModel;

        try {
            $query = OwnerScopedQuery::apply($subscriptionModel::query())
                ->with('items')
                ->orderByDesc('created_at')
                ->orderByDesc((new $subscriptionModel)->getKeyName());

            $this->constrainToBillable($query, $selfOnlyActor);
            $models = $query->limit($scanLimit)->get();
        } catch (Throwable) {
            return collect();
        }

        return $models->map(fn ($model): UnifiedSubscription => UnifiedSubscription::fromChip($model))->values();
    }

    private function constrainToBillable(Builder $query, ?Model $billable): void
    {
        if ($billable === null) {
            return;
        }

        $model = $query->getModel();

        if ($model instanceof Subscription) {
            $query->where('user_id', $billable->getKey());

            return;
        }

        if (in_array('billable_type', $model->getFillable(), true)) {
            $query->where('billable_type', $billable->getMorphClass())
                ->where('billable_id', (string) $billable->getKey());
        }
    }
}
