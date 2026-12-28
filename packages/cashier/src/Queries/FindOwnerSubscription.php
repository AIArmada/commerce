<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Queries;

use AIArmada\Cashier\Support\OwnerScopedQuery;
use AIArmada\Cashier\Support\UnifiedSubscription;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Cashier\Cashier as StripeCashier;
use Laravel\Cashier\Subscription;
use Throwable;

final class FindOwnerSubscription
{
    public function handle(string $gateway, string $id): ?UnifiedSubscription
    {
        $id = mb_trim($id);

        if ($id === '') {
            return null;
        }

        return $this->many([['gateway' => $gateway, 'id' => $id]])->first();
    }

    /**
     * Resolve subscriptions by owner scope, grouped into one query per gateway.
     *
     * @param  list<array{gateway: string, id: string}>  $references
     * @return Collection<string, UnifiedSubscription>
     */
    public function many(array $references): Collection
    {
        $grouped = [];

        foreach ($references as $reference) {
            $gateway = $reference['gateway'];
            $id = mb_trim($reference['id']);

            if ($id !== '' && ($gateway !== 'chip' || Str::isUuid($id))) {
                $grouped[$gateway][$id] = $id;
            }
        }

        $subscriptions = collect();

        foreach ($grouped as $gateway => $ids) {
            $models = $this->models($gateway, array_values($ids));

            foreach ($models as $model) {
                $subscription = $gateway === 'stripe'
                    ? UnifiedSubscription::fromStripe($model)
                    : UnifiedSubscription::fromChip($model);

                $subscriptions->put($gateway . ':' . $subscription->id, $subscription);
            }
        }

        return $subscriptions;
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Model>
     */
    private function models(string $gateway, array $ids): Collection
    {
        try {
            if ($gateway === 'stripe' && class_exists(Subscription::class)) {
                $modelClass = StripeCashier::$subscriptionModel;

                if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
                    return collect();
                }

                /** @var class-string<Model> $modelClass */
                return OwnerScopedQuery::apply($modelClass::query())
                    ->with('items')
                    ->whereKey($ids)
                    ->get();
            }

            if ($gateway === 'chip' && \class_exists(CashierChip::class)) {
                $model = CashierChip::$subscriptionModel;

                return OwnerScopedQuery::apply($model::query())
                    ->with(['billable', 'items'])
                    ->whereKey($ids)
                    ->get();
            }
        } catch (Throwable) {
            return collect();
        }

        return collect();
    }
}
