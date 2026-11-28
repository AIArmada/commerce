<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Queries;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Policies\SubscriptionPolicy;
use AIArmada\Cashier\Support\BillingOwnerScope;
use AIArmada\Cashier\Support\OwnerScopedQuery;
use Illuminate\Database\Eloquent\Model;

final class BillableOptionsQuery
{
    /**
     * @return array<string, string>
     */
    public function options(?Model $actor = null, int $limit = 100): array
    {
        $billableModel = BillingOwnerScope::billableModel();

        if ($billableModel === null || ! is_a($billableModel, Model::class, true)) {
            return [];
        }

        if (! $actor instanceof Model) {
            return [];
        }

        $policy = app(SubscriptionPolicy::class);

        $billables = OwnerScopedQuery::apply($billableModel::query())
            ->limit(min(200, max(1, $limit)))
            ->get();

        if ($actor instanceof $billableModel) {
            $self = OwnerScopedQuery::apply($billableModel::query())
                ->whereKey($actor->getKey())
                ->first();

            if ($self instanceof Model && ! $billables->contains(fn (Model $billable): bool => (string) $billable->getKey() === (string) $self->getKey())) {
                $billables->push($self);
            }
        }

        return $billables
            ->filter(fn (Model $billable): bool => $policy->viewBillable($actor, $billable))
            ->mapWithKeys(fn (Model $billable): array => [
                (string) $billable->getKey() => (string) ($billable->getAttribute('name') ?? $billable->getAttribute('email') ?? $billable->getKey()),
            ])
            ->all();
    }

    public function find(?Model $actor, string $billableId): ?BillableContract
    {
        $billableModel = BillingOwnerScope::billableModel();

        if ($billableModel === null || ! is_a($billableModel, Model::class, true) || mb_trim($billableId) === '') {
            return null;
        }

        if (! $actor instanceof Model) {
            return null;
        }

        $billable = OwnerScopedQuery::apply($billableModel::query())
            ->whereKey($billableId)
            ->first();

        if (! $billable instanceof BillableContract) {
            return null;
        }

        if (! app(SubscriptionPolicy::class)->viewBillable($actor, $billable)) {
            return null;
        }

        return $billable;
    }
}
