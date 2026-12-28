<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\Tax\Models\TaxExemption;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;

final class ExemptableEntityQuery
{
    /**
     * @return array<class-string<Model>, string>
     */
    public static function classes(): array
    {
        $classes = [];

        foreach ((array) config('tax.features.exemptions.entities', []) as $class => $definition) {
            if (! is_string($class) || ! is_a($class, Model::class, true) || ! is_array($definition)) {
                continue;
            }

            $label = $definition['label'] ?? null;
            $hasOwner = in_array(HasOwner::class, class_uses_recursive($class), true);

            if (is_string($label) && ($hasOwner || ($definition['global'] ?? false) === true)) {
                $classes[$class] = $label;
            }
        }

        return $classes;
    }

    /**
     * @return array<string, string>
     */
    public static function types(): array
    {
        $types = [];

        foreach (self::classes() as $class => $label) {
            $types[(string) Relation::getMorphAlias($class)] = $label;
        }

        return $types;
    }

    /**
     * @return class-string<Model>|null
     */
    public static function resolve(string $type): ?string
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        return array_key_exists($class, self::classes()) ? $class : null;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function scope(Builder $query): Builder
    {
        $class = $query->getModel()::class;

        if (! in_array(HasOwner::class, class_uses_recursive($class), true)) {
            return $query;
        }

        $config = OwnerScopeConfigFactory::forModelClass($class);

        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);
            OwnerContext::assertResolvedOrExplicitGlobal($owner);

            $query = OwnerQuery::applyToEloquentBuilder(
                $query->withoutGlobalScope(OwnerScope::class),
                $owner,
                false,
                $config->ownerTypeColumn,
                $config->ownerIdColumn,
            );
        }

        if (method_exists($class, 'contactMethods')) {
            $query->with('contactMethods');
        }

        return $query;
    }

    /**
     * @return Builder<Model>|null
     */
    public static function query(string $type): ?Builder
    {
        $class = self::resolve($type);

        return $class === null ? null : self::scope($class::query());
    }

    /**
     * @param  Builder<TaxExemption>  $query
     * @return Builder<TaxExemption>
     */
    public static function registered(Builder $query): Builder
    {
        return $query->whereIn('exemptable_type', array_keys(self::types()));
    }

    public static function constrainMorph(MorphTo $relation): void
    {
        $constraints = [];

        foreach (array_keys(self::classes()) as $class) {
            $constraints[$class] = static fn (Builder $query): Builder => self::scope($query);

            if (method_exists($class, 'contactMethods')) {
                $relation->morphWith([$class => ['contactMethods']]);
            }
        }

        $relation->constrain($constraints);
    }

    public static function label(Model $entity): string
    {
        if ($entity::class === 'AIArmada\\Customers\\Models\\Customer') {
            $name = method_exists($entity, 'getFullNameAttribute')
                ? (string) $entity->getAttribute('full_name')
                : (string) ($entity->getAttributes()['full_name'] ?? $entity->getAttributes()['name'] ?? '');
            $email = null;

            if ($entity->relationLoaded('contactMethods')) {
                $email = $entity->getRelation('contactMethods')
                    ->filter(static fn (Model $method): bool => $method->getAttribute('type') === 'email'
                        && $method->getAttribute('normalized_value') !== null)
                    ->sortBy([
                        ['is_primary', 'desc'],
                        ['sort_order', 'asc'],
                    ])
                    ->first()
                    ?->getAttribute('normalized_value');
            } elseif (method_exists($entity, 'contactMethods')) {
                $email = $entity->contactMethods()
                    ->where('type', 'email')
                    ->whereNotNull('normalized_value')
                    ->orderByDesc('is_primary')
                    ->orderBy('sort_order')
                    ->value('normalized_value');
            }

            return filled($email) ? "{$name} ({$email})" : $name;
        }

        $attributes = $entity->getAttributes();

        return (string) ($attributes['name'] ?? $attributes['email'] ?? $entity->getKey());
    }
}
