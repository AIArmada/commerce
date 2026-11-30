<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Laravel\Cashier\Subscription;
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

    /**
     * @var list<string>
     */
    private const BILLABLE_MORPH_METHODS = ['billable', 'user', 'customer'];

    public static function apply(Builder $query, ?Model $owner = null, ?bool $includeGlobal = null): Builder
    {
        $target = $query->getModel();
        $billableModel = BillingOwnerScope::billableModel();
        $billableConfig = $billableModel === null ? null : BillingOwnerScope::billableOwnerConfig();
        $targetNative = BillingOwnerScope::modelOwnerConfig($target::class);
        $targetEffective = BillingOwnerScope::effectiveOwnerConfig($target::class);
        $targetIsBillable = $billableModel !== null && is_a($target::class, $billableModel, true);

        if ($billableConfig === null && $targetEffective === null) {
            return OwnerScopeConfigFactory::fromGlobal()->enabled
                ? self::empty($query)
                : $query;
        }

        $owner ??= BillingOwnerScope::resolveOwner(
            $targetNative?->enabled === true
                ? $targetEffective
                : ($billableConfig ?? $targetEffective),
        );

        if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
            return self::empty($query);
        }

        $includeGlobal ??= $targetNative?->enabled === true
            ? ($targetEffective->includeGlobal ?? false)
            : ($billableConfig->includeGlobal ?? $targetEffective->includeGlobal ?? false);

        if ($owner === null) {
            $includeGlobal = false;
        }

        $relationApplied = false;

        if ($billableModel !== null && $billableConfig !== null && ! $targetIsBillable) {
            $relation = self::billableRelation($target, $billableModel);

            if ($relation !== null) {
                $query = self::applyBillableRelation($query, $relation['relation'], $relation['config'], $owner, $includeGlobal);
                $relationApplied = true;
            } elseif ($targetNative?->enabled === true || self::hasBillableRelationCandidate($target)) {
                return self::empty($query);
            }
        }

        if ($targetNative?->enabled === true) {
            return self::applyOwnerTuple($query, $targetNative, $owner, $includeGlobal);
        }

        if ($relationApplied) {
            return $query;
        }

        if ($targetEffective !== null) {
            return self::applyOwnerTuple($query, $targetEffective, $owner, $includeGlobal);
        }

        return self::empty($query);
    }

    private static function applyBillableRelation(
        Builder $query,
        BelongsTo $relation,
        OwnerScopeConfig $config,
        ?Model $owner,
        bool $includeGlobal,
    ): Builder {
        $foreignKey = $query->qualifyColumn($relation->getForeignKeyName());

        if ($relation instanceof MorphTo) {
            $billableModel = BillingOwnerScope::billableModel();

            if ($billableModel === null) {
                return self::empty($query);
            }

            $related = new $billableModel;
            $morphType = $query->qualifyColumn($relation->getMorphType());

            return $query
                ->where($morphType, $related->getMorphClass())
                ->whereIn(
                    $foreignKey,
                    self::ownerScopedKeys($related, $config, $owner, $includeGlobal, $relation->getOwnerKeyName()),
                );
        }

        return $query->whereIn(
            $foreignKey,
            self::ownerScopedKeys($relation->getRelated(), $config, $owner, $includeGlobal, $relation->getOwnerKeyName()),
        );
    }

    /**
     * @param  class-string<Model>  $billableModel
     * @return array{relation: BelongsTo, config: OwnerScopeConfig}|null
     */
    private static function billableRelation(Model $target, string $billableModel): ?array
    {
        $targetNative = BillingOwnerScope::modelOwnerConfig($target::class);

        foreach (self::BILLABLE_RELATION_METHODS as $method) {
            if (! method_exists($target, $method)) {
                continue;
            }

            $reflection = new ReflectionMethod($target, $method);

            if (! $reflection->isPublic() || $reflection->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            try {
                $relation = $target->{$method}();
            } catch (Throwable) {
                continue;
            }

            if (! $relation instanceof BelongsTo) {
                continue;
            }

            if ($relation instanceof MorphTo) {
                if ($targetNative !== null && $relation->getMorphType() === $targetNative->ownerTypeColumn) {
                    continue;
                }

                if (! in_array($method, self::BILLABLE_MORPH_METHODS, true)) {
                    continue;
                }

                $config = BillingOwnerScope::effectiveOwnerConfig($billableModel);

                if ($config === null) {
                    continue;
                }

                return ['relation' => $relation, 'config' => $config];
            }

            $related = $relation->getRelated();

            if (! self::relationMatchesBillable($target, $relation, $related, $billableModel)) {
                continue;
            }

            $config = BillingOwnerScope::effectiveOwnerConfig($related::class)
                ?? BillingOwnerScope::effectiveOwnerConfig($billableModel);

            if ($config === null) {
                continue;
            }

            return ['relation' => $relation, 'config' => $config];
        }

        return null;
    }

    /** @param class-string<Model> $billableModel */
    private static function relationMatchesBillable(
        Model $target,
        BelongsTo $relation,
        Model $related,
        string $billableModel,
    ): bool {
        if ($related instanceof $billableModel) {
            return true;
        }

        if (! $target instanceof Subscription) {
            return false;
        }

        $billable = new $billableModel;

        return $related->getConnectionName() === $billable->getConnectionName()
            && $related->getTable() === $billable->getTable()
            && $relation->getForeignKeyName() === $related->getForeignKey();
    }

    private static function hasBillableRelationCandidate(Model $target): bool
    {
        $targetNative = BillingOwnerScope::modelOwnerConfig($target::class);

        foreach (self::BILLABLE_RELATION_METHODS as $method) {
            if (! method_exists($target, $method)) {
                continue;
            }

            $reflection = new ReflectionMethod($target, $method);

            if (! $reflection->isPublic() || $reflection->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            try {
                $relation = $target->{$method}();
            } catch (Throwable) {
                continue;
            }

            if (! $relation instanceof BelongsTo) {
                continue;
            }

            if ($relation instanceof MorphTo) {
                if ($targetNative !== null && $relation->getMorphType() === $targetNative->ownerTypeColumn) {
                    continue;
                }

                if (! in_array($method, self::BILLABLE_MORPH_METHODS, true)) {
                    continue;
                }

                return true;
            }

            if ($method === 'owner' && ! self::relationUsesBillableTable($relation->getRelated())) {
                continue;
            }

            return true;
        }

        return false;
    }

    private static function relationUsesBillableTable(Model $related): bool
    {
        $billableModel = BillingOwnerScope::billableModel();

        if ($billableModel === null) {
            return false;
        }

        $billable = new $billableModel;

        return $related->getConnectionName() === $billable->getConnectionName()
            && $related->getTable() === $billable->getTable();
    }

    /**
     * @return Builder<Model>
     */
    private static function ownerScopedKeys(
        Model $model,
        OwnerScopeConfig $config,
        ?Model $owner,
        bool $includeGlobal,
        ?string $ownerKey = null,
    ): Builder {
        /** @var Builder<Model> $query */
        $query = $model->newQuery();

        return BillingOwnerScope::constrainQuery($query, $owner, $config, $includeGlobal)
            ->select($ownerKey ?? $model->getKeyName());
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
