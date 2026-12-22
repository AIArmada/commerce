<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Queries;

use AIArmada\Authz\Features\Authorization\Api\AssignedRoleIdsQuery;
use AIArmada\CommerceSupport\Data\RecordReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Spatie\Permission\PermissionRegistrar;

final readonly class DatabaseAssignedRoleIdsQuery implements AssignedRoleIdsQuery
{
    public function __construct(private PermissionRegistrar $registrar) {}

    public function forRecord(RecordReference $record, string $guard, bool $restrictToCurrentTeam): array
    {
        $table = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $modelMorphKey = (string) config('permission.column_names.model_morph_key', 'model_id');
        $rolePivotKey = (string) $this->registrar->pivotRole;
        $teamsKey = (string) $this->registrar->teamsKey;

        $roleClass = $this->registrar->getRoleClass();
        if (! is_subclass_of($roleClass, Model::class)) {
            throw new LogicException('The configured role must extend Eloquent Model.');
        }

        $role = new $roleClass;
        $roleTable = $role->getTable();

        $query = DB::table($table . ' as assignments')
            ->join($roleTable . ' as definitions', 'definitions.' . $role->getKeyName(), '=', 'assignments.' . $rolePivotKey)
            ->where('assignments.' . $modelMorphKey, $record->id)
            ->where('assignments.model_type', $record->type)
            ->where('definitions.guard_name', $guard);

        if ($this->registrar->teams) {
            $query->where(function (Builder $query) use ($teamsKey): void {
                $query->whereColumn('assignments.' . $teamsKey, 'definitions.' . $teamsKey)
                    ->orWhere(static fn (Builder $query): Builder => $query->whereNull('assignments.' . $teamsKey)->whereNull('definitions.' . $teamsKey));
            });

            if ($restrictToCurrentTeam) {
                $query->where('assignments.' . $teamsKey, $this->registrar->getPermissionsTeamId());
            }
        }

        /** @var list<string> $roleIds */
        $roleIds = array_values($query
            ->pluck('assignments.' . $rolePivotKey)
            ->map(static fn (mixed $roleId): string => (string) $roleId)
            ->unique()
            ->all());

        return $roleIds;
    }
}
