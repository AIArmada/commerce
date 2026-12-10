<?php

declare(strict_types=1);

namespace AIArmada\Events\Platform;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

trait ScopesByEventOwner
{
    public static function bootScopesByEventOwner(): void
    {
        static::addGlobalScope(EventWriteGuard::OWNER_SCOPE, function (Builder $builder): void {
            if (! self::eventOwnerScopeEnabled()) {
                return;
            }

            $owner = OwnerContext::resolve();

            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                sprintf('%s requires an owner context or explicit global context.', $builder->getModel()::class),
            );

            $model = $builder->getModel();
            $morphRelation = static::eventOwnerMorphRelation();

            if ($morphRelation !== null) {
                $builder->whereHasMorph(
                    $morphRelation,
                    '*',
                    function (Builder $relationQuery, string $type) use ($owner): void {
                        $relatedClass = Relation::getMorphedModel($type) ?? $type;

                        if (! is_a($relatedClass, Model::class, true)) {
                            $relationQuery->whereRaw('1 = 0');

                            return;
                        }

                        $related = new $relatedClass;

                        if ($owner instanceof Model
                            && $related->getMorphClass() === $owner->getMorphClass()) {
                            $relationQuery->whereKey($owner->getKey());

                            return;
                        }

                        if (! self::hasOwnerBoundary($relatedClass)) {
                            $relationQuery->whereRaw('1 = 0');
                        }
                    },
                );
            } elseif (static::eventOwnerRelation() !== null) {
                $builder->whereHas(static::eventOwnerRelation());
            }

            $eventIdColumn = static::eventOwnerEventIdColumn();

            if ($eventIdColumn === null) {
                return;
            }

            $eventClass = ModelResolver::eventClass();
            $event = new $eventClass;

            $builder->where(function (Builder $eventQuery) use ($model, $event, $eventClass, $eventIdColumn): void {
                $eventQuery
                    ->whereNull($model->qualifyColumn($eventIdColumn))
                    ->orWhereIn(
                        $model->qualifyColumn($eventIdColumn),
                        $eventClass::query()->select($event->qualifyColumn($event->getKeyName())),
                    );
            });
        });

        static::saving(self::guardEventOwnerWrite(...));
        static::deleting(self::guardEventOwnerWrite(...));
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithoutOwnerScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE);
    }

    public function ownerScopeSourceType(): ?string
    {
        return $this->ownerScopeSourceModel()?->getMorphClass();
    }

    public function ownerScopeSourceId(): string | int | null
    {
        return $this->ownerScopeSourceModel()?->getKey();
    }

    private function ownerScopeSourceModel(): ?Model
    {
        $relation = static::eventOwnerRelation();

        return $relation === null ? null : self::resolveRelationPath($this, $relation);
    }

    protected static function eventOwnerRelation(): ?string
    {
        return 'event';
    }

    protected static function eventOwnerMorphRelation(): ?string
    {
        return null;
    }

    protected static function eventOwnerEventIdColumn(): ?string
    {
        return null;
    }

    /**
     * @return class-string<Model>
     */
    protected static function eventOwnerRootClass(): string
    {
        return ModelResolver::eventClass();
    }

    public static function eventOwnerScopeEnabled(): bool
    {
        return OwnerScopeConfigFactory::forModelClass(static::eventOwnerRootClass())->enabled;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private static function hasOwnerBoundary(string $modelClass): bool
    {
        if (method_exists($modelClass, 'ownerScopeConfig')) {
            return OwnerScopeConfigFactory::forModelClass($modelClass)->enabled;
        }

        if (method_exists($modelClass, 'eventOwnerScopeEnabled')) {
            return $modelClass::eventOwnerScopeEnabled();
        }

        return EventSubmissionOwnerScope::supports($modelClass)
            && OwnerScopeConfigFactory::forModelClass(ModelResolver::eventClass())->enabled;
    }

    private static function guardEventOwnerWrite(Model $model): void
    {
        if (! self::eventOwnerScopeEnabled()) {
            return;
        }

        $eventIdColumn = static::eventOwnerEventIdColumn();
        $eventId = $eventIdColumn === null ? null : $model->getAttribute($eventIdColumn);

        if ($eventId !== null) {
            EventWriteGuard::findOrFail((string) $eventId);
        }

        if ($eventIdColumn !== null && $model->exists) {
            $originalEventId = $model->getRawOriginal($eventIdColumn);

            if ($originalEventId !== null && (string) $originalEventId !== (string) $eventId) {
                EventWriteGuard::findOrFail((string) $originalEventId);
            }
        }

        $morphRelation = static::eventOwnerMorphRelation();

        if ($morphRelation !== null) {
            self::guardMorphOwner($model, $morphRelation);
        }

        self::guardRelatedOwnerWrite($model, static::eventOwnerRelation(), $eventId !== null);
    }

    private static function guardRelatedOwnerWrite(Model $model, ?string $relation, bool $hasEventId): void
    {
        if ($relation === null || ($relation === 'event' && $hasEventId)) {
            return;
        }

        if ($model->exists && $model->isDirty()) {
            $persisted = $model->newInstance([], true);
            $persisted->setRawAttributes($model->getRawOriginal(), true);
            self::assertRelatedOwner($persisted, $relation);
        }

        self::assertRelatedOwner($model, $relation);
    }

    private static function assertRelatedOwner(Model $model, string $relation): void
    {
        $related = self::resolveRelationPath($model, $relation);

        if (! $related instanceof Model) {
            throw new AuthorizationException(sprintf(
                'A visible owner-scoped parent is required to write %s records.',
                $model::class,
            ));
        }

        self::assertVisibleOwnerModel($related);
    }

    private static function guardMorphOwner(Model $model, string $relationName): void
    {
        [$typeColumn, $idColumn] = match ($relationName) {
            'approvable' => ['approvable_type', 'approvable_id'],
            'actionable' => ['actionable_type', 'actionable_id'],
            'blockable' => ['blockable_type', 'blockable_id'],
            'manageable' => ['manageable_type', 'manageable_id'],
            'recurrenceTarget' => ['recurrence_target_type', 'recurrence_target_id'],
            'reportable' => ['reportable_type', 'reportable_id'],
            'revisable' => ['revisable_type', 'revisable_id'],
            'verifiable' => ['verifiable_type', 'verifiable_id'],
            default => throw new InvalidArgumentException(sprintf('%s must be a morphTo relation.', $relationName)),
        };
        $type = $model->getAttribute($typeColumn);
        $id = $model->getAttribute($idColumn);

        if (($type === null) !== ($id === null)) {
            throw new InvalidArgumentException(sprintf(
                '%s type and id must both be present.',
                str($relationName)->headline()->lower()->toString(),
            ));
        }

        if ($type === null || $id === null) {
            throw new AuthorizationException(sprintf(
                'A %s is required to write %s records.',
                str($relationName)->headline()->lower()->toString(),
                $model::class,
            ));
        }

        if ($model->exists
            && ($model->getOriginal($typeColumn) !== $type
                || (string) $model->getOriginal($idColumn) !== (string) $id)) {
            throw new InvalidArgumentException(sprintf(
                '%s ownership cannot be reassigned after creation.',
                str($relationName)->headline()->toString(),
            ));
        }

        $model->unsetRelation($relationName);
        $related = $model->getRelationValue($relationName);

        if (! $related instanceof Model) {
            throw new AuthorizationException(sprintf(
                'A visible %s is required to write %s records.',
                str($relationName)->headline()->lower()->toString(),
                $model::class,
            ));
        }

        self::assertVisibleOwnerModel($related);
    }

    private static function resolveRelationPath(Model $model, string $path): ?Model
    {
        $related = $model;

        foreach (explode('.', $path) as $relationName) {
            $related->unsetRelation($relationName);
            $related = $related->getRelationValue($relationName);

            if (! $related instanceof Model) {
                return null;
            }
        }

        return $related;
    }

    private static function assertVisibleOwnerModel(Model $model): void
    {
        $owner = OwnerContext::resolve();

        if ($owner instanceof Model
            && $model->getMorphClass() === $owner->getMorphClass()
            && (string) $model->getKey() === (string) $owner->getKey()) {
            return;
        }

        $eventClass = ModelResolver::eventClass();

        if ($model instanceof $eventClass) {
            EventWriteGuard::findOrFail($model);

            return;
        }

        $modelClass = $model::class;

        if (method_exists($modelClass, 'ownerScopeConfig')) {
            if (! OwnerScopeConfigFactory::forModelClass($modelClass)->enabled) {
                throw new AuthorizationException(sprintf(
                    '%s does not expose an owner-safe boundary.',
                    $modelClass,
                ));
            }

            OwnerWriteGuard::findOrFailForOwner($modelClass, $model->getKey());

            return;
        }

        if (self::hasOwnerBoundary($modelClass)) {
            if (! OwnerScopeOverride::withoutIncludeGlobal(
                static fn (): bool => $modelClass::query()->whereKey($model->getKey())->exists(),
            )) {
                throw new AuthorizationException(sprintf(
                    'Cross-owner write blocked for %s.',
                    $modelClass,
                ));
            }

            return;
        }

        throw new AuthorizationException(sprintf(
            '%s does not expose an owner-safe boundary.',
            $modelClass,
        ));
    }
}
