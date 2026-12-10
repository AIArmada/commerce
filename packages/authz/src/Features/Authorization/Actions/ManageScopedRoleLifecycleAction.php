<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Contracts\ScopedAssignmentRestorationPolicy;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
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

final readonly class ManageScopedRoleLifecycleAction
{
    public function __construct(private PermissionRegistrar $registrar) {}

    /** @return array{scoped_roles: list<array<string, mixed>>, scoped_permissions: list<array<string, mixed>>} */
    public function snapshot(RecordReference $record): array
    {
        $actor = $this->actor($record);

        if (! $this->registrar->teams) {
            return ['scoped_roles' => [], 'scoped_permissions' => []];
        }

        return $actor->getConnection()->transaction(function () use ($actor): array {
            $this->lockActor($actor);

            return [
                'scoped_roles' => $this->snapshotRows($actor, 'model_has_roles', $this->registrar->pivotRole),
                'scoped_permissions' => $this->snapshotRows($actor, 'model_has_permissions', $this->registrar->pivotPermission),
            ];
        });
    }

    public function detach(RecordReference $record): void
    {
        $actor = $this->actor($record);

        if (! $this->registrar->teams) {
            return;
        }

        $actor->getConnection()->transaction(function () use ($actor): void {
            $this->lockActor($actor);

            $connection = $actor->getConnection();
            $modelKey = (string) config('permission.column_names.model_morph_key', 'model_id');

            $connection->table('model_has_roles')->where($modelKey, $actor->getKey())->where('model_type', $actor->getMorphClass())->whereNotNull($this->registrar->teamsKey)->delete();
            $connection->table('model_has_permissions')->where($modelKey, $actor->getKey())->where('model_type', $actor->getMorphClass())->whereNotNull($this->registrar->teamsKey)->delete();
        });

        $this->invalidate($actor);
    }

    /** @param array<string, mixed> $snapshot */
    public function restore(RecordReference $record, array $snapshot, ?ScopedAssignmentRestorationPolicy $policy = null): void
    {
        $actor = $this->actor($record);

        if (count($snapshot) !== 2 || ! array_key_exists('scoped_roles', $snapshot) || ! array_key_exists('scoped_permissions', $snapshot)) {
            throw new AuthorizationException('Invalid scoped authorization snapshot.');
        }

        $roles = $this->validatedRows($actor, $snapshot['scoped_roles'], $this->registrar->pivotRole);
        $permissions = $this->validatedRows($actor, $snapshot['scoped_permissions'], $this->registrar->pivotPermission);

        if ($roles === [] && $permissions === []) {
            return;
        }

        if (! $this->registrar->teams) {
            throw new AuthorizationException('Scoped authorization restoration requires teams.');
        }

        $connection = $actor->getConnection();
        $teamKey = $this->registrar->teamsKey;
        $scopeIds = array_values(array_unique(array_column([...$roles, ...$permissions], $teamKey)));

        $connection->transaction(function () use ($actor, $roles, $permissions, $scopeIds, $teamKey, $policy): void {
            $scopes = AuthzScope::query()->whereKey($scopeIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();

            $this->lockActor($actor);

            $this->restoreAssignments($actor, new Role, 'model_has_roles', $this->registrar->pivotRole, $roles, $scopes, $teamKey, $policy);
            $this->restoreAssignments($actor, new Permission, 'model_has_permissions', $this->registrar->pivotPermission, $permissions, $scopes, $teamKey, $policy);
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

        if ((new Role)->getConnection() !== $connection || (new Permission)->getConnection() !== $connection || (new AuthzScope)->getConnection() !== $connection) {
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
            ->whereNotNull($this->registrar->teamsKey);
    }

    /** @return list<array<string, mixed>> */
    private function snapshotRows(Model $actor, string $table, string $definitionKey): array
    {
        $columns = [$definitionKey, 'model_type', (string) config('permission.column_names.model_morph_key', 'model_id'), $this->registrar->teamsKey];

        return array_values($this->assignments($actor, $table)
            ->orderBy($this->registrar->teamsKey)
            ->orderBy($definitionKey)
            ->get($columns)
            ->map(static fn (object $row): array => get_object_vars($row))
            ->all());
    }

    /** @return list<array<string, string>> */
    private function validatedRows(Model $actor, mixed $rows, string $definitionKey): array
    {
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new AuthorizationException('Invalid scoped authorization assignments.');
        }

        $modelKey = (string) config('permission.column_names.model_morph_key', 'model_id');
        $teamKey = $this->registrar->teamsKey;
        $validated = [];

        foreach ($rows as $row) {
            if (! is_array($row)
                || count($row) !== 4
                || ($row[$modelKey] ?? null) !== (string) $actor->getKey()
                || ($row['model_type'] ?? null) !== $actor->getMorphClass()
                || ! is_string($row[$definitionKey] ?? null)
                || ! Str::isUuid($row[$definitionKey])
                || ! is_string($row[$teamKey] ?? null)
                || ! Str::isUuid($row[$teamKey])) {
                throw new AuthorizationException('Invalid scoped authorization assignment.');
            }

            $definitionId = mb_strtolower($row[$definitionKey]);
            $scopeId = mb_strtolower($row[$teamKey]);

            $validated[$scopeId . ':' . $definitionId] = [
                $definitionKey => $definitionId,
                $teamKey => $scopeId,
                $modelKey => (string) $actor->getKey(),
                'model_type' => $actor->getMorphClass(),
            ];
        }

        return array_values($validated);
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @param  array<string, AuthzScope>  $scopes
     */
    private function restoreAssignments(Model $actor, Model $definition, string $table, string $definitionKey, array $rows, array $scopes, string $teamKey, ?ScopedAssignmentRestorationPolicy $policy): void
    {
        if ($rows === []) {
            return;
        }

        $ids = array_values(array_unique(array_column($rows, $definitionKey)));
        $definitions = $definition->newQuery()->whereKey($ids)->orderBy($definition->getKeyName())->lockForUpdate()->get()->keyBy($definition->getKeyName());
        $guards = Guard::getNames($actor);
        $insert = [];

        foreach ($rows as $row) {
            $scope = $scopes[$row[$teamKey]] ?? null;
            if ($scope === null) {
                continue;
            }

            $record = $definitions->get($row[$definitionKey]);

            if ($record === null) {
                continue;
            }

            if (! $guards->contains($record->getAttribute('guard_name'))
                || ($definition instanceof Role && $record->getAttribute($teamKey) !== $row[$teamKey]
                    && ($record->getAttribute($teamKey) !== null || config('authz.scopes.enforce', true)))) {
                throw new AuthorizationException('Authorization definition is invalid for the actor guard or scope.');
            }

            $policy?->assertRestorable(
                new RecordReference($actor->getMorphClass(), (string) $actor->getKey()),
                new RecordReference($scope->scopeable_type, (string) $scope->scopeable_id),
                (string) $record->getAttribute('name'),
                $definition instanceof Role,
            );

            $insert[] = $row;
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
