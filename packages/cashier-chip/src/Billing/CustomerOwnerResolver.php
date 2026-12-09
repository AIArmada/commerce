<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Billing;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

interface CustomerOwnerResolver
{
    /**
     * Constrain a customer list query to the given owner.
     *
     * A null owner means explicit global context: models with an owner tuple
     * narrow to global-only rows, while models without one return the query
     * unfiltered. A resolved owner must narrow the query to provably-owned
     * records, failing closed (no rows) when ownership cannot be proven.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function scopeQuery(Builder $query, ?Model $owner): Builder;

    public function canAccess(Model $record, ?Model $owner): bool;
}
