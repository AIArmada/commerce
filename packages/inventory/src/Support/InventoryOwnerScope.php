<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class InventoryOwnerScope
{
    public static function isEnabled(): bool
    {
        return OwnerScopeConfigFactory::fromConfig('inventory.owner')->enabled;
    }

    public static function includeGlobal(): bool
    {
        return OwnerScopeConfigFactory::fromConfig('inventory.owner')->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();
    }

    public static function resolveOwner(): ?Model
    {
        if (! self::isEnabled()) {
            return null;
        }

        return OwnerContext::resolve();
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function applyToLocationQuery(Builder $query): Builder
    {
        if (! self::isEnabled()) {
            return $query;
        }

        $owner = self::resolveOwner();
        $includeGlobal = self::includeGlobal();

        $model = $query->getModel();
        OwnerContext::assertResolvedOrExplicitGlobal($owner, sprintf('%s requires an owner context or explicit global context.', $model::class));

        if (method_exists($model, 'scopeForOwner') && is_callable([$model, 'scopeForOwner'])) {
            /** @var Builder<TModel> $scoped */
            $scoped = $model->scopeForOwner($query, $owner, $includeGlobal);

            return $scoped;
        }

        return OwnerQuery::applyToEloquentBuilder($query, $owner, $includeGlobal);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function applyToMovementQuery(Builder $query): Builder
    {
        if (! self::isEnabled()) {
            return $query;
        }

        return $query->where(function (Builder $builder): void {
            $builder
                ->whereHas('fromLocation', fn (Builder $locationQuery): Builder => self::applyToLocationQuery($locationQuery))
                ->orWhereHas('toLocation', fn (Builder $locationQuery): Builder => self::applyToLocationQuery($locationQuery));
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function forMutation(Builder $query): Builder
    {
        if (! self::isEnabled()) {
            return $query;
        }

        $owner = self::resolveOwner();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return OwnerQuery::applyToEloquentBuilder($query, $owner, false);
    }

    public static function isCurrentContextGlobalOnly(): bool
    {
        return self::isEnabled() && self::resolveOwner() === null;
    }

    public static function cacheKeySuffix(): string
    {
        if (! self::isEnabled()) {
            return 'owner=disabled';
        }

        $owner = self::resolveOwner();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        $ownerKey = $owner === null
            ? 'null'
            : $owner->getMorphClass() . ':' . $owner->getKey();

        return 'owner=' . $ownerKey . '|includeGlobal=' . (self::includeGlobal() ? '1' : '0');
    }
}
