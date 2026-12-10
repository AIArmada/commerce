<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Support\ManagedScopeLock;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Guard;
use Spatie\Permission\PermissionRegistrar;

final readonly class AssignExistingRole
{
    public function __construct(private PermissionRegistrar $registrar) {}

    public function execute(RecordReference $record, string $name, string $guard, string | int | null $scope): bool
    {
        if ($scope !== null && (! $this->registrar->teams || ! is_string($scope) || ! Str::isUuid($scope))) {
            return false;
        }

        $query = Role::query()->where('name', $name)->where('guard_name', $guard);

        if ($this->registrar->teams) {
            $query->where($this->registrar->teamsKey, $scope);
        }

        $role = $query->first();

        if ($role === null) {
            return false;
        }

        try {
            $model = EloquentRecordReference::resolve($record);
        } catch (ModelNotFoundException | InvalidArgumentException) {
            return false;
        }

        if ($model === null) {
            return false;
        }

        if ($model instanceof Authenticatable || method_exists($model, 'assignRole')) {
            $guards = Guard::getNames($model);

            if (! $guards->contains($guard) && (! $guards->isEmpty() || Guard::getDefaultName($model) !== $guard)) {
                return false;
            }
        } elseif ($scope === null || ! in_array($guard, (array) config('authz.guards', []), true)) {
            return false;
        }

        $attributes = [
            $this->registrar->pivotRole => $role->getKey(),
            (string) config('permission.column_names.model_morph_key', 'model_id') => $model->getKey(),
            'model_type' => $model->getMorphClass(),
        ];

        if ($this->registrar->teams) {
            $attributes[$this->registrar->teamsKey] = $scope;
        }

        $connection = $role->getConnection();

        if ($model->getConnection() !== $connection) {
            return false;
        }

        $inserted = $connection->transaction(function () use ($connection, $query, $role, $attributes, $model, $scope): ?bool {
            if (! ManagedScopeLock::tryAcquire($connection, [$scope])) {
                return null;
            }

            if ($model->newQuery()->whereKey($model->getKey())->lockForUpdate()->first() === null) {
                return null;
            }

            if ((clone $query)->whereKey($role->getKey())->lockForUpdate()->first() === null) {
                return null;
            }

            $pivot = $connection->table((string) config('permission.table_names.model_has_roles', 'model_has_roles'));

            if ((clone $pivot)->where($attributes)->exists()) {
                return false;
            }

            return $connection->table('model_has_roles')->insert($attributes);
        });

        if ($inserted === null) {
            return false;
        }

        if ($inserted) {
            $model->unsetRelation('roles')->unsetRelation('permissions');
            $this->registrar->forgetCachedPermissions();

            if (config('permission.events_enabled', false)) {
                event(new RoleAttachedEvent($model, [$role->getKey()]));
            }
        }

        return true;
    }
}
