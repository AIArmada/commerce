<?php

declare(strict_types=1);

use AIArmada\Authz\AuthzServiceProvider;
use AIArmada\Authz\Features\Authorization\Api\AuthorizationApi;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class AuthzGateTarget extends Model
{
    protected $guarded = [];
}

class AuthzGatePolicyLessTarget extends Model
{
    protected $guarded = [];
}

class AuthzGateTargetPolicy
{
    use AuthorizesModelPermissions;

    public function view(User $user, AuthzGateTarget $target): bool
    {
        return false;
    }

    public function inspect(User $user, AuthzGateTarget $target): bool
    {
        return $this->hasModelPermission($user, AuthzGateTarget::class, 'viewAny');
    }

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, AuthzGateTarget::class, 'viewAny');
    }
}

function authzGateUser(string $email): User
{
    return User::query()->create([
        'name' => 'Gate Deferral User',
        'email' => $email,
        'password' => 'secret',
    ]);
}

beforeEach(function (): void {
    setPermissionsTeamId(null);
    Gate::policy(AuthzGateTarget::class, AuthzGateTargetPolicy::class);
});

describe('model policy gate deferral', function (): void {
    it('never lets a universal wildcard bypass a registered policy denial', function (): void {
        $user = authzGateUser('gate-wildcard@example.com');
        $user->givePermissionTo(Permission::findOrCreate('*', 'web'));

        expect(Gate::forUser($user)->allows('view', new AuthzGateTarget))->toBeFalse()
            ->and(Gate::forUser($user)->allows('inspect', new AuthzGateTarget))->toBeTrue()
            ->and(Gate::forUser($user)->allows('anything.else'))->toBeTrue();
    });

    it('never lets super admin bypass a registered policy denial', function (): void {
        $user = authzGateUser('gate-super-admin@example.com');
        $user->assignRole(Role::findOrCreate((string) config('authz.super_admin_role'), 'web'));

        expect(Gate::forUser($user)->allows('view', new AuthzGateTarget))->toBeFalse()
            ->and(Gate::forUser($user)->allows('inspect', new AuthzGateTarget))->toBeTrue()
            ->and(Gate::forUser($user)->allows('viewAny', AuthzGateTarget::class))->toBeTrue()
            ->and(Gate::forUser($user)->allows('unlisted.ability'))->toBeTrue()
            ->and(Gate::forUser($user)->allows('view', new AuthzGatePolicyLessTarget))->toBeTrue();
    });

    it('still grants super admin and wildcards for guard-string arguments', function (): void {
        $superAdmin = authzGateUser('gate-super-guard@example.com');
        $superAdmin->assignRole(Role::findOrCreate((string) config('authz.super_admin_role'), 'web'));

        $wildcard = authzGateUser('gate-wildcard-guard@example.com');
        $wildcard->givePermissionTo(Permission::findOrCreate('orders.*', 'web'));

        expect(Gate::forUser($superAdmin)->allows('orders.view', 'web'))->toBeTrue()
            ->and(Gate::forUser($wildcard)->allows('orders.view', 'web'))->toBeTrue();
    });

    it('rejects enabling Spatie wildcard permissions alongside authz wildcards', function (): void {
        config()->set('authz.wildcard_permissions', true);
        config()->set('permission.enable_wildcard_permission', true);

        $provider = app()->getProvider(AuthzServiceProvider::class);
        $assert = new ReflectionMethod($provider, 'assertConfiguration');

        expect(fn () => $assert->invoke($provider))->toThrow(InvalidArgumentException::class);
    });

    it('returns null safely when super admin gate hook receives a null user', function (): void {
        expect(Gate::forUser(null)->allows('orders.view'))->toBeFalse();
    });
});

describe('permission catalog integration', function (): void {
    it('merges catalog capabilities into custom permissions with config override', function (): void {
        app(PermissionCatalog::class)->registerCapability('signal-report.deliverEmail', 'Deliver email', 'Signals');
        config()->set('authz.custom_permissions', [
            'signal-report.deliverEmail' => 'Custom deliver label',
            'signal-report.export' => 'Export report',
        ]);

        $custom = app(AuthorizationApi::class)->getCustomPermissions();

        expect($custom['signal-report.deliverEmail'])->toBe('Custom deliver label')
            ->and($custom['signal-report.export'])->toBe('Export report')
            ->and($custom)->toHaveKey('commerce-support.deleteReport');
    });

    it('merges catalog permission names into authz:sync', function (): void {
        $catalog = app(PermissionCatalog::class);
        $catalog->registerModelActions(AuthzGateTarget::class, ['export']);
        $catalog->registerCapability('signal-report.deliverEmail', 'Deliver email', 'Signals');

        config()->set('authz.guards', ['web']);
        config()->set('authz.sync', [
            'permissions' => ['orders.view'],
            'roles' => [],
        ]);

        $expected = array_values(array_unique([
            'orders.view',
            ...$catalog->allPermissionNames(),
        ]));

        $this->artisan('authz:sync')
            ->expectsOutput('Synced ' . count($expected) . ' permissions and 0 roles.')
            ->assertExitCode(0);

        foreach ($expected as $permission) {
            expect(Permission::where('name', $permission)->exists())->toBeTrue();
        }
    });
});
