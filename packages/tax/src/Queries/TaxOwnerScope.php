<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class TaxOwnerScope
{
    /**
     * Resolve the owner for a tax calculation or zone lookup.
     *
     * @param  array<string, mixed>  $context
     * @param  class-string<Model>  $modelClass
     */
    public static function resolve(array $context, string $modelClass = TaxZone::class): ?Model
    {
        $config = OwnerScopeConfigFactory::forModelClass($modelClass);

        if (! $config->enabled) {
            return null;
        }

        $owner = $config->owner !== null
            ? OwnerContext::resolveConfigured($config)
            : ($context['owner'] ?? OwnerContext::resolve());

        if ($owner !== null && ! $owner instanceof Model) {
            throw new InvalidArgumentException('Tax owner context must be an Eloquent model or null.');
        }

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            'Tax calculation requires an owner context or explicit global context.',
        );

        return $owner;
    }

    /**
     * Apply the package owner boundary to a tax query.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, mixed>  $context
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, array $context): Builder
    {
        $modelClass = $query->getModel()::class;
        $config = OwnerScopeConfigFactory::forModelClass($modelClass);

        if (! $config->enabled) {
            return $query;
        }

        $owner = self::resolve($context, $modelClass);

        return OwnerQuery::applyToEloquentBuilder(
            $query->withoutGlobalScope(OwnerScope::class),
            $owner,
            includeGlobal: self::includesGlobal($modelClass),
            ownerTypeColumn: $config->ownerTypeColumn,
            ownerIdColumn: $config->ownerIdColumn,
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, mixed>  $context
     * @return Builder<TModel>
     */
    public static function applyStrict(Builder $query, array $context = []): Builder
    {
        $modelClass = $query->getModel()::class;
        $config = OwnerScopeConfigFactory::forModelClass($modelClass);

        if (! $config->enabled) {
            return $query;
        }

        return OwnerQuery::applyToEloquentBuilder(
            $query->withoutGlobalScope(OwnerScope::class),
            self::resolve($context, $modelClass),
            includeGlobal: false,
            ownerTypeColumn: $config->ownerTypeColumn,
            ownerIdColumn: $config->ownerIdColumn,
        );
    }

    /** @param class-string<Model> $modelClass */
    public static function includesGlobal(string $modelClass = TaxZone::class): bool
    {
        $config = OwnerScopeConfigFactory::forModelClass($modelClass);

        return $config->enabled && $config->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<int|string>  $ids
     * @return Collection<int, TModel>
     */
    public static function lockWritable(Builder $query, array $ids): Collection
    {
        if (in_array(HasUuids::class, class_uses_recursive($query->getModel()), true)) {
            $normalized = [];

            foreach ($ids as $id) {
                if (! is_string($id) || ! Str::isUuid($id)) {
                    throw new AuthorizationException('Tax record is not accessible in the current owner scope.');
                }

                $normalized[] = mb_strtolower($id);
            }

            $ids = $normalized;
        }

        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return new Collection;
        }

        $config = OwnerScopeConfigFactory::forModelClass($query->getModel()::class);

        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
            $query = OwnerQuery::applyToEloquentBuilder(
                $query->withoutGlobalScope(OwnerScope::class),
                $owner,
                includeGlobal: false,
                ownerTypeColumn: $config->ownerTypeColumn,
                ownerIdColumn: $config->ownerIdColumn,
            );
        }

        $records = $query->whereKey($ids)
            ->orderBy($query->getModel()->getQualifiedKeyName())
            ->lockForUpdate()
            ->get();

        if ($records->count() !== count($ids)) {
            throw new AuthorizationException('Tax record is not accessible in the current owner scope.');
        }

        return $records;
    }
}
