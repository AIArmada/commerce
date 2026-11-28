<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use ReflectionMethod;
use Throwable;

final class OwnerScopedQuery
{
    /**
     * Relation methods that may prove a billing relationship to the configured billable.
     *
     * @var list<string>
     */
    private const BILLABLE_RELATION_METHODS = ['billable', 'user', 'customer', 'owner'];

    public static function apply(Builder $query, ?Model $owner = null, ?bool $includeGlobal = null): Builder
    {
        $billableConfig = BillingOwnerScope::billableOwnerConfig();
        $targetConfig = BillingOwnerScope::effectiveOwnerConfig($query->getModel()::class);
        $targetNativeConfig = BillingOwnerScope::modelOwnerConfig($query->getModel()::class);

        if ($billableConfig === null && $targetConfig === null) {
            return (bool) config('commerce-support.owner.enabled', false)
                ? self::empty($query)
                : $query;
        }

        $owner ??= BillingOwnerScope::resolveOwner(
            $targetNativeConfig?->enabled === true
                ? $targetConfig
                : ($billableConfig ?? $targetConfig),
        );

        if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
            return self::empty($query);
        }

        $includeGlobal ??= $targetNativeConfig?->enabled === true
            ? ($targetConfig?->includeGlobal ?? false)
            : ($billableConfig?->includeGlobal ?? $targetConfig?->includeGlobal ?? false);

        if ($owner === null) {
            $includeGlobal = false;
        }

        if ($targetNativeConfig?->enabled === true) {
            return self::applyOwnerTuple($query, $targetNativeConfig, $owner, $includeGlobal);
        }

        $relationScoped = self::applyBillableRelation($query, $owner, $includeGlobal);

        if ($relationScoped !== null) {
            return $relationScoped;
        }

        if ($targetConfig !== null) {
            return self::applyOwnerTuple($query, $targetConfig, $owner, $includeGlobal);
        }

        return $billableConfig === null ? $query : self::empty($query);
    }

    private static function applyBillableRelation(Builder $query, ?Model $owner, bool $includeGlobal): ?Builder
    {
        $billableModel = BillingOwnerScope::billableModel();

        if ($billableModel === null) {
            return null;
        }

        $relation = self::billableRelation($query->getModel());

        if ($relation === null) {
            return null;
        }

        if ($relation instanceof MorphTo) {
            $config = BillingOwnerScope::effectiveOwnerConfig($billableModel);

            if ($config === null) {
                return null;
            }

            $related = new $billableModel;
            $query->where($relation->getMorphType(), $related->getMorphClass())
                ->whereIn($relation->getForeignKeyName(), self::ownerScopedKeys($related, $config, $owner, $includeGlobal));

            return $query;
        }

        $related = $relation->getRelated();
        $config = self::relationOwnerConfig($related, $billableModel);

        if ($config === null) {
            return null;
        }

        $query->whereIn(
            $relation->getForeignKeyName(),
            self::ownerScopedKeys($related, $config, $owner, $includeGlobal),
        );

        return $query;
    }

    private static function billableRelation(Model $model): ?BelongsTo
    {
        $targetConfig = BillingOwnerScope::modelOwnerConfig($model::class);

        foreach (self::BILLABLE_RELATION_METHODS as $method) {
            if (! method_exists($model, $method)) {
                continue;
            }

            $reflection = new ReflectionMethod($model, $method);

            if (! $reflection->isPublic() || $reflection->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            try {
                $relation = $model->{$method}();
            } catch (Throwable) {
                continue;
            }

            if (! $relation instanceof BelongsTo) {
                continue;
            }

            if ($relation instanceof MorphTo) {
                if ($targetConfig !== null && $relation->getMorphType() === $targetConfig->ownerTypeColumn) {
                    continue;
                }

                if (! in_array($method, ['billable', 'user', 'customer'], true)) {
                    continue;
                }

                return $relation;
            }

            if (self::relationMatchesBillable($relation->getRelated())) {
                return $relation;
            }
        }

        return null;
    }

    private static function relationMatchesBillable(Model $related): bool
    {
        $billableModel = BillingOwnerScope::billableModel();

        if ($billableModel === null) {
            return false;
        }

        if ($related instanceof $billableModel || is_a($related::class, $billableModel, true)) {
            return true;
        }

        $billable = new $billableModel;

        return $related->getConnectionName() === $billable->getConnectionName()
            && $related->getTable() === $billable->getTable();
    }

    private static function relationOwnerConfig(Model $related, string $billableModel): ?OwnerScopeConfig
    {
        $config = BillingOwnerScope::effectiveOwnerConfig($related::class);

        if ($config !== null) {
            return $config;
        }

        $configuredConfig = BillingOwnerScope::effectiveOwnerConfig($billableModel);

        if ($configuredConfig === null) {
            return null;
        }

        $billable = new $billableModel;

        if ($related->getConnectionName() !== $billable->getConnectionName() || $related->getTable() !== $billable->getTable()) {
            return null;
        }

        return $configuredConfig;
    }

    /**
     * @return Builder<Model>
     */
    private static function ownerScopedKeys(
        Model $model,
        OwnerScopeConfig $config,
        ?Model $owner,
        bool $includeGlobal,
    ): Builder {
        /** @var Builder<Model> $query */
        $query = $model->newQuery();

        return BillingOwnerScope::constrainQuery($query, $owner, $config, $includeGlobal)
            ->select($model->getKeyName());
    }

    private static function applyOwnerTuple(
        Builder $query,
        OwnerScopeConfig $config,
        ?Model $owner,
        bool $includeGlobal,
    ): Builder {
        return BillingOwnerScope::constrainQuery($query, $owner, $config, $includeGlobal);
    }

    private static function empty(Builder $query): Builder
    {
        return $query->withoutGlobalScope(OwnerScope::class)->whereRaw('1 = 0');
    }
}
