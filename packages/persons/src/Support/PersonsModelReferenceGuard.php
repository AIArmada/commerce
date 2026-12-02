<?php

declare(strict_types=1);

namespace AIArmada\Persons\Support;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class PersonsModelReferenceGuard
{
    public function lockTarget(Model $target, Model $dependent): Model
    {
        if (! $target->exists || $target->getKey() === null) {
            throw new InvalidArgumentException('Assignment requires a persisted target.');
        }

        if ($target->getConnection() !== $dependent->getConnection()) {
            throw new LogicException('Assignment requires a shared database connection with the target.');
        }

        return OwnerScopeOverride::withoutIncludeGlobal(fn (): Model => $target->newQuery()
            ->whereKey($target->getKey())
            ->lockForUpdate()
            ->firstOrFail());
    }

    /**
     * @param  class-string<Model>|null  $modelClass
     */
    public function resolve(?string $modelClass, mixed $id, string $field): ?Model
    {
        if ($id === null) {
            return null;
        }

        if ((! is_string($id) && ! is_int($id)) || (is_string($id) && mb_trim($id) === '')) {
            throw new InvalidArgumentException(sprintf('The %s reference must be a non-empty scalar identifier.', $field));
        }

        if ($modelClass === null) {
            throw new InvalidArgumentException(sprintf(
                'The %s reference cannot be saved until its model is configured.',
                $field,
            ));
        }

        if (! class_exists($modelClass) || ! is_a($modelClass, Model::class, true)) {
            throw new InvalidArgumentException(sprintf(
                'The configured model for %s must be an Eloquent model.',
                $field,
            ));
        }

        if (in_array(HasUuids::class, class_uses_recursive($modelClass), true) && (! is_string($id) || ! Str::isUuid($id))) {
            throw new InvalidArgumentException(sprintf('The %s reference must be a valid UUID.', $field));
        }

        if ($this->usesOwnerScope($modelClass)) {
            return OwnerWriteGuard::findOrFailForOwner($modelClass, (string) $id);
        }

        /** @var Model|null $model */
        $model = $modelClass::query()->find($id);

        if (! $model instanceof Model) {
            throw new InvalidArgumentException(sprintf('The referenced %s does not exist.', $field));
        }

        return $model;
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
