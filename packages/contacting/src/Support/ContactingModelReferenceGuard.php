<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Support;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class ContactingModelReferenceGuard
{
    public function resolve(?string $type, ?string $id, ?ConnectionInterface $connection = null): ?Model
    {
        if ($type === null && $id === null) {
            return null;
        }

        if ($type === null || $id === null) {
            throw new InvalidArgumentException('Model reference type and id must both be present or both be null.');
        }

        if (mb_trim($type) === '' || mb_trim($id) === '') {
            throw new InvalidArgumentException('Model reference type and id must not be blank.');
        }

        $modelClass = $this->modelClass($type);

        if ($connection !== null && (new $modelClass)->getConnection() !== $connection) {
            throw new LogicException('Contact cascade deletion requires a shared database connection.');
        }

        if ($this->usesOwnerScope($modelClass)) {
            return OwnerWriteGuard::findOrFailForOwner($modelClass, $id, lockForUpdate: $connection !== null);
        }

        $query = $modelClass::query();

        if ($connection !== null) {
            $query->lockForUpdate();
        }

        /** @var Model|null $model */
        $model = $query->find($id);

        if (! $model instanceof Model) {
            throw new InvalidArgumentException('The referenced model does not exist.');
        }

        return $model;
    }

    public function resolveModel(Model $model, string $argument = 'model', ?ConnectionInterface $connection = null): Model
    {
        if (! $model->exists) {
            throw new InvalidArgumentException(sprintf('The %s must be persisted.', $argument));
        }

        $key = $model->getKey();

        if ((! is_string($key) && ! is_int($key)) || (string) $key === '') {
            throw new InvalidArgumentException(sprintf('The %s must have a non-empty key.', $argument));
        }

        $resolved = $this->resolve($model->getMorphClass(), (string) $key, $connection);

        if (! $resolved instanceof Model) {
            throw new InvalidArgumentException(sprintf('The %s does not exist.', $argument));
        }

        return $resolved;
    }

    /**
     * @param  list<string>  $ids
     */
    public function lockForCascade(string $type, array $ids, ConnectionInterface $connection): void
    {
        if ($ids === []) {
            return;
        }

        if (mb_trim($type) === '') {
            throw new InvalidArgumentException('Model reference type and id must not be blank.');
        }

        $modelClass = $this->modelClass($type);
        $model = new $modelClass;

        if ($model->getConnection() !== $connection) {
            throw new LogicException('Contact cascade deletion requires a shared database connection.');
        }

        foreach ($ids as $id) {
            if (mb_trim($id) === '') {
                throw new InvalidArgumentException('Model reference type and id must not be blank.');
            }
        }

        if ($this->usesOwnerScope($modelClass)) {
            OwnerWriteGuard::lockAllForOwner($modelClass, $ids);

            return;
        }

        if (in_array(HasUuids::class, class_uses_recursive($model), true) && in_array($model->getKeyName(), $model->uniqueIds(), true)) {
            foreach ($ids as $id) {
                if (! Str::isUuid($id)) {
                    throw new InvalidArgumentException('The referenced model does not exist.');
                }
            }

            $ids = array_map(mb_strtolower(...), $ids);
        }

        $key = $model->getQualifiedKeyName();
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        foreach (array_chunk($ids, 200) as $chunk) {
            $records = $model->newQuery()->whereKey($chunk)->orderBy($key)->lockForUpdate()->get([$key]);

            if ($records->count() !== count($chunk)) {
                throw new InvalidArgumentException('The referenced model does not exist.');
            }
        }
    }

    /**
     * @return class-string<Model>
     */
    private function modelClass(string $type): string
    {
        $modelClass = Relation::getMorphedModel($type) ?? $type;

        if (! class_exists($modelClass) || ! is_a($modelClass, Model::class, true)) {
            throw new InvalidArgumentException('The model reference type is invalid.');
        }

        return $modelClass;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function usesOwnerScope(string $modelClass): bool
    {
        if (method_exists($modelClass, 'ownerScopeConfig')) {
            return $modelClass::ownerScopeConfig()->enabled;
        }

        return method_exists($modelClass, 'scopeForOwner');
    }
}
