<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Support\UserRoleChecker;
use AIArmada\Authz\Support\UserWildcardPermissions;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Spatie\Permission\Guard;
use Spatie\Permission\PermissionRegistrar;

final readonly class ManageGlobalRoleLifecycleAction
{
    public function __construct(private PermissionRegistrar $registrar) {}

    /** @return array{model_has_roles: list<array<string, mixed>>, model_has_permissions: list<array<string, mixed>>} */
    public function snapshot(RecordReference $record): array
    {
        $actor = $this->actor($record);

        return $actor->getConnection()->transaction(function () use ($actor): array {
            $this->lockActor($actor);

            return [
                'model_has_roles' => $this->snapshotRows($actor, 'model_has_roles', $this->registrar->pivotRole),
                'model_has_permissions' => $this->snapshotRows($actor, 'model_has_permissions', $this->registrar->pivotPermission),
            ];
        });
    }

    public function detach(RecordReference $record): void
    {
        $actor = $this->actor($record);

        $actor->getConnection()->transaction(function () use ($actor): void {
            $this->lockActor($actor);

            $connection = $actor->getConnection();
            $modelKey = (string) config('permission.column_names.model_morph_key', 'model_id');

            if ($this->registrar->teams) {
                $connection->table('model_has_roles')->where($modelKey, $actor->getKey())->where('model_type', $actor->getMorphClass())->whereNull($this->registrar->teamsKey)->delete();
                $connection->table('model_has_permissions')->where($modelKey, $actor->getKey())->where('model_type', $actor->getMorphClass())->whereNull($this->registrar->teamsKey)->delete();
            } else {
                $connection->table('model_has_roles')->where($modelKey, $actor->getKey())->where('model_type', $actor->getMorphClass())->delete();
                $connection->table('model_has_permissions')->where($modelKey, $actor->getKey())->where('model_type', $actor->getMorphClass())->delete();
            }
        });

        $this->invalidate($actor);
    }

    /** @param array<string, mixed> $snapshot */
    public function restore(RecordReference $record, array $snapshot): void
    {
        $actor = $this->actor($record);

        if (count($snapshot) !== 2 || ! array_key_exists('model_has_roles', $snapshot) || ! array_key_exists('model_has_permissions', $snapshot)) {
            throw new AuthorizationException('Invalid global authorization snapshot.');
        }

        $roles = $this->validatedRows($actor, $snapshot['model_has_roles'], $this->registrar->pivotRole);
        $permissions = $this->validatedRows($actor, $snapshot['model_has_permissions'], $this->registrar->pivotPermission);

        if ($roles === [] && $permissions === []) {
            return;
        }

        $connection = $actor->getConnection();
        $teamKey = $this->registrar->teamsKey;

        $connection->transaction(function () use ($actor, $roles, $permissions, $teamKey): void {
            $this->lockActor($actor);

            $this->restoreAssignments($actor, new Role, 'model_has_roles', $this->registrar->pivotRole, $roles, $teamKey);
            $this->restoreAssignments($actor, new Permission, 'model_has_permissions', $this->registrar->pivotPermission, $permissions, $teamKey);
        });

        $this->invalidate($actor);
    }

    private function actor(RecordReference $record): Model
    {
        $actor = EloquentRecordReference::resolve($record);

        if (! $actor instanceof Model || $actor->getMorphClass() !== $record->type || ! Str::isUuid($record->id) || ! method_exists($actor, 'assignRole')) {
            throw new AuthorizationException('A canonical authorization actor is required.');
        }

        $connection = $actor->getConnection();

        if ((new Role)->getConnection() !== $connection || (new Permission)->getConnection() !== $connection) {
            throw new AuthorizationException('Authorization mutations require a shared database connection.');
        }

        return $actor;
    }

    private function lockActor(Model $actor): void
    {
        $actor->newQuery()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
    }

    private function assignments(Model $actor, string $table): Builder
    {
        return $actor->getConnection()->table((string) config("permission.table_names.{$table}", $table))
            ->where((string) config('permission.column_names.model_morph_key', 'model_id'), $actor->getKey())
            ->where('model_type', $actor->getMorphClass())
            ->when($this->registrar->teams, fn (Builder $query): Builder => $query->whereNull($this->registrar->teamsKey));
    }

    /** @return list<array<string, mixed>> */
    private function snapshotRows(Model $actor, string $table, string $definitionKey): array
    {
        $columns = [$definitionKey, 'model_type', (string) config('permission.column_names.model_morph_key', 'model_id')];

        if ($this->registrar->teams) {
            $columns[] = $this->registrar->teamsKey;
        }

        return array_values($this->assignments($actor, $table)
            ->orderBy($definitionKey)
            ->get($columns)
            ->map(static fn (object $row): array => get_object_vars($row))
            ->all());
    }

    /** @return list<array<string, string|null>> */
    private function validatedRows(Model $actor, mixed $rows, string $definitionKey): array
    {
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new AuthorizationException('Invalid global authorization assignments.');
        }

        $modelKey = (string) config('permission.column_names.model_morph_key', 'model_id');
        $teamKey = $this->registrar->teamsKey;
        $validated = [];

        foreach ($rows as $row) {
            if (! is_array($row)
                || count($row) !== ($this->registrar->teams ? 4 : 3)
                || ($row[$modelKey] ?? null) !== (string) $actor->getKey()
                || ($row['model_type'] ?? null) !== $actor->getMorphClass()
                || ! is_string($row[$definitionKey] ?? null)
                || ! Str::isUuid($row[$definitionKey])
                || ($this->registrar->teams && (! array_key_exists($teamKey, $row) || $row[$teamKey] !== null))) {
                throw new AuthorizationException('Invalid global authorization assignment.');
            }

            $definitionId = mb_strtolower($row[$definitionKey]);
            $validated[$definitionId] = [
                $definitionKey => $definitionId,
                ...($this->registrar->teams ? [$teamKey => null] : []),
                $modelKey => (string) $actor->getKey(),
                'model_type' => $actor->getMorphClass(),
            ];
        }

        return array_values($validated);
    }

    /**
     * @param  list<array<string, string|null>>  $rows
     */
    private function restoreAssignments(Model $actor, Model $definition, string $table, string $definitionKey, array $rows, string $teamKey): void
    {
        if ($rows === []) {
            return;
        }

        $ids = array_values(array_unique(array_column($rows, $definitionKey)));
        $definitions = $definition->newQuery()->whereKey($ids)->orderBy($definition->getKeyName())->lockForUpdate()->get()->keyBy($definition->getKeyName());
        $guards = Guard::getNames($actor);
        $existing = $this->assignments($actor, $table)->whereIn($definitionKey, $ids)->pluck($definitionKey)->map(static fn (mixed $id): string => (string) $id)->all();
        $insert = [];

        foreach ($rows as $row) {
            $record = $definitions->get((string) $row[$definitionKey]);

            if ($record === null) {
                continue;
            }

            if (! $guards->contains($record->getAttribute('guard_name'))
                || ($this->registrar->teams && $definition instanceof Role && $record->getAttribute($teamKey) !== null)) {
                throw new AuthorizationException('Authorization definition is invalid for the actor guard or scope.');
            }

            if (! in_array($row[$definitionKey], $existing, true)) {
                $insert[] = $row;
            }
        }

        foreach (array_chunk($insert, 100) as $batch) {
            if ($table === 'model_has_roles') {
                $actor->getConnection()->table('model_has_roles')->insertOrIgnore($batch);
            } else {
                $actor->getConnection()->table('model_has_permissions')->insertOrIgnore($batch);
            }
        }
    }

    private function invalidate(Model $actor): void
    {
        $actor->unsetRelation('roles')->unsetRelation('permissions');
        $this->registrar->forgetCachedPermissions();
        UserRoleChecker::flushGlobalRoleCache();
        UserWildcardPermissions::flushCache();
    }
}
