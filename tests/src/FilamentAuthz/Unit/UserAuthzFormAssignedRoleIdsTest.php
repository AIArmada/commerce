<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Api\AssignedRoleIdsQuery;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Queries\DatabaseAssignedRoleIdsQuery;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\FilamentAuthz\Support\UserAuthzForm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * @return list<string>
 */
function invokeGetAssignedRoleIds(Model $record): array
{
    $method = new ReflectionMethod(UserAuthzForm::class, 'getAssignedRoleIds');

    /** @var list<string> $result */
    $result = $method->invoke(null, $record);

    return $result;
}

describe('UserAuthzForm assigned role ids query', function (): void {
    it('resolves AssignedRoleIdsQuery without instantiating RoleAdministration write dependencies', function (): void {
        expect(app(AssignedRoleIdsQuery::class))->toBeInstanceOf(DatabaseAssignedRoleIdsQuery::class);
    });

    it('returns empty list without querying for models without roles relation or unsaved models', function (): void {
        $registrar = app(PermissionRegistrar::class);
        $previousTeams = $registrar->teams;
        $registrar->teams = true;

        try {
            $withoutRoles = new class extends Model {};
            $unsavedUser = new User;

            DB::flushQueryLog();
            DB::enableQueryLog();

            expect(invokeGetAssignedRoleIds($withoutRoles))->toBe([])
                ->and(invokeGetAssignedRoleIds($unsavedUser))->toBe([])
                ->and(DB::getQueryLog())->toBeEmpty();
        } finally {
            DB::disableQueryLog();
            $registrar->teams = $previousTeams;
        }
    });

    it('filters teams, global roles, guards, and mismatched pivots in a single query', function (): void {
        $registrar = app(PermissionRegistrar::class);
        $teamsKey = (string) $registrar->teamsKey;
        $pivotRole = (string) $registrar->pivotRole;
        $pivotTable = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $morphKey = (string) config('permission.column_names.model_morph_key', 'model_id');
        $previousTeams = $registrar->teams;
        $previousGuard = config('authz.guards');
        $previousScoped = config('filament-authz.scoped_to_tenant');
        $previousCentral = config('filament-authz.central_app');

        $teamA = '01920000-0000-7000-8000-000000000701';
        $teamB = '01920000-0000-7000-8000-000000000702';

        try {
            $registrar->teams = true;
            config()->set('authz.guards', ['web']);
            config()->set('filament-authz.scoped_to_tenant', true);
            config()->set('filament-authz.central_app', false);

            $user = User::query()->create([
                'name' => 'Scoped Role User',
                'email' => 'scoped-role-user-' . uniqid() . '@example.com',
                'password' => 'secret',
            ]);

            $teamAWeb1 = Role::create(['name' => 'team-a-editor', 'guard_name' => 'web', $teamsKey => $teamA]);
            $teamAWeb2 = Role::create(['name' => 'team-a-viewer', 'guard_name' => 'web', $teamsKey => $teamA]);
            $teamAApi = Role::create(['name' => 'team-a-api', 'guard_name' => 'api', $teamsKey => $teamA]);
            $teamBWeb = Role::create(['name' => 'team-b-editor', 'guard_name' => 'web', $teamsKey => $teamB]);
            $globalWeb = Role::create(['name' => 'global-web', 'guard_name' => 'web', $teamsKey => null]);
            $globalApi = Role::create(['name' => 'global-api', 'guard_name' => 'api', $teamsKey => null]);

            DB::table($pivotTable)->insert([
                [$pivotRole => $teamAWeb1->getKey(), 'model_type' => $user->getMorphClass(), $morphKey => $user->getKey(), $teamsKey => $teamA],
                [$pivotRole => $teamAWeb2->getKey(), 'model_type' => $user->getMorphClass(), $morphKey => $user->getKey(), $teamsKey => $teamA],
                [$pivotRole => $teamAApi->getKey(), 'model_type' => $user->getMorphClass(), $morphKey => $user->getKey(), $teamsKey => $teamA],
                [$pivotRole => $teamBWeb->getKey(), 'model_type' => $user->getMorphClass(), $morphKey => $user->getKey(), $teamsKey => $teamB],
                [$pivotRole => $teamBWeb->getKey(), 'model_type' => $user->getMorphClass(), $morphKey => $user->getKey(), $teamsKey => $teamA],
                [$pivotRole => $globalWeb->getKey(), 'model_type' => $user->getMorphClass(), $morphKey => $user->getKey(), $teamsKey => null],
                [$pivotRole => $globalApi->getKey(), 'model_type' => $user->getMorphClass(), $morphKey => $user->getKey(), $teamsKey => null],
            ]);

            setPermissionsTeamId($teamA);

            DB::flushQueryLog();
            DB::enableQueryLog();
            $teamARoles = invokeGetAssignedRoleIds($user);
            $teamAQueryCount = count(DB::getQueryLog());

            expect($teamARoles)->toEqualCanonicalizing([(string) $teamAWeb1->getKey(), (string) $teamAWeb2->getKey()])
                ->and($teamAQueryCount)->toBe(1);

            setPermissionsTeamId(null);

            DB::flushQueryLog();
            $globalRoles = invokeGetAssignedRoleIds($user);
            $globalQueryCount = count(DB::getQueryLog());

            expect($globalRoles)->toBe([(string) $globalWeb->getKey()])
                ->and($globalQueryCount)->toBe(1);

            config()->set('filament-authz.central_app', true);

            DB::flushQueryLog();
            $allRoles = invokeGetAssignedRoleIds($user);
            $allQueryCount = count(DB::getQueryLog());

            expect($allRoles)->toEqualCanonicalizing([
                (string) $teamAWeb1->getKey(),
                (string) $teamAWeb2->getKey(),
                (string) $teamBWeb->getKey(),
                (string) $globalWeb->getKey(),
            ])->and($allQueryCount)->toBe(1);

            $singleRoleUser = User::query()->create([
                'name' => 'Single Role User',
                'email' => 'single-role-user-' . uniqid() . '@example.com',
                'password' => 'secret',
            ]);
            DB::table($pivotTable)->insert([
                [$pivotRole => $teamAWeb1->getKey(), 'model_type' => $singleRoleUser->getMorphClass(), $morphKey => $singleRoleUser->getKey(), $teamsKey => $teamA],
            ]);

            DB::flushQueryLog();
            $singleResult = app(AssignedRoleIdsQuery::class)->forRecord(
                new RecordReference($singleRoleUser->getMorphClass(), (string) $singleRoleUser->getKey()),
                'web',
                false,
            );
            $singleQueryCount = count(DB::getQueryLog());

            expect($singleResult)->toBe([(string) $teamAWeb1->getKey()])
                ->and($singleQueryCount)->toBe($allQueryCount);
        } finally {
            DB::disableQueryLog();
            $registrar->teams = $previousTeams;
            config()->set('authz.guards', $previousGuard);
            config()->set('filament-authz.scoped_to_tenant', $previousScoped);
            config()->set('filament-authz.central_app', $previousCentral);
            setPermissionsTeamId(null);
        }
    });

    it('preserves the non-team role ids lookup path', function (): void {
        $registrar = app(PermissionRegistrar::class);
        $previousTeams = $registrar->teams;

        try {
            $registrar->teams = false;

            $user = User::query()->create([
                'name' => 'Non Team User',
                'email' => 'non-team-user-' . uniqid() . '@example.com',
                'password' => 'secret',
            ]);
            $role = Role::create(['name' => 'non-team-editor', 'guard_name' => 'web']);
            $user->assignRole($role);

            expect(invokeGetAssignedRoleIds($user))->toBe([(string) $role->getKey()]);
        } finally {
            $registrar->teams = $previousTeams;
        }
    });
});
