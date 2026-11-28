<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Queries;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Support\BillingOwnerScope;
use AIArmada\Cashier\Support\OwnerScopedQuery;
use Illuminate\Database\Eloquent\Model;

final class BillableOptionsQuery
{
    /**
     * @return array<string, string>
     */
    public function options(int $limit = 100): array
    {
        $billableModel = BillingOwnerScope::billableModel();

        if ($billableModel === null || ! is_a($billableModel, Model::class, true)) {
            return [];
        }

        return OwnerScopedQuery::apply($billableModel::query())
            ->limit(min(200, max(1, $limit)))
            ->get()
            ->mapWithKeys(fn (Model $billable): array => [
                (string) $billable->getKey() => (string) ($billable->getAttribute('name') ?? $billable->getAttribute('email') ?? $billable->getKey()),
            ])
            ->all();
    }

    public function find(string $billableId): ?BillableContract
    {
        $billableModel = BillingOwnerScope::billableModel();

        if ($billableModel === null || ! is_a($billableModel, Model::class, true) || mb_trim($billableId) === '') {
            return null;
        }

        $billable = OwnerScopedQuery::apply($billableModel::query())
            ->whereKey($billableId)
            ->first();

        return $billable instanceof BillableContract ? $billable : null;
    }
}
