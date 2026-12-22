<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Impersonation\Actions\ImpersonateManager;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentAuthz\Http\Controllers\ImpersonateController;
use AIArmada\FilamentAuthz\Http\Middleware\AuthenticateImpersonation;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

class ImpersonationPlainUser extends Authenticatable
{
    use HasUuids;

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    public function getTable(): string
    {
        return 'users';
    }
}

class ImpersonationCustomUser extends ImpersonationPlainUser
{
    public function canImpersonate(): bool
    {
        return true;
    }
}

class ImpersonationDeniedPanelUser extends ImpersonationPlainUser implements FilamentUser
{
    public function canAccessPanel(Panel $panel): bool
    {
        return false;
    }
}

function withFilamentMissingLoginRedirect(callable $callback): void
{
    $getter = Closure::bind(static fn (): mixed => self::$redirectToCallback, null, Authenticate::class);
    $setter = Closure::bind(static function (mixed $value): void {
        self::$redirectToCallback = $value;
    }, null, Authenticate::class);
    $previous = $getter();
    Authenticate::redirectUsing(static fn (): string => route('login'));

    try {
        $callback();
    } finally {
        $setter($previous);
    }
}

beforeEach(function (): void {
    config()->set('authz.scopes.enforce', false);
    config()->set('authz.impersonate.guard', 'web');
    setPermissionsTeamId(null);
});

describe('ImpersonateController', function (): void {
    it('resolves user model class from configured impersonation guard provider', function (): void {
        config()->set('auth.guards.custom.provider', 'custom_users');
        config()->set('auth.providers.custom_users.model', User::class);

        $method = new ReflectionMethod(ImpersonateController::class, 'resolveUserModelClass');

        /** @var class-string $resolved */
        $resolved = $method->invoke(null, 'custom');

        expect($resolved)->toBe(User::class);
    });

    it('falls back to root path for invalid redirect targets', function (): void {
        $method = new ReflectionMethod(ImpersonateController::class, 'sanitizeRedirectPath');

        expect($method->invoke(null, 'https://evil.example/owned'))->toBe('/')
            ->and($method->invoke(null, '//evil.example/owned'))->toBe('/')
            ->and($method->invoke(null, '/not-a-registered-panel'))->toBe('/');
    });

    it('uses the impersonation manager session contract for route-based impersonation', function (): void {
        $superAdminRole = Role::findOrCreate((string) config('authz.super_admin_role'), 'web');

        $impersonator = User::query()->create([
            'name' => 'Impersonator',
            'email' => 'impersonator@example.com',
            'password' => 'secret',
        ]);
        $impersonator->assignRole($superAdminRole);

        $target = User::query()->create([
            'name' => 'Target User',
            'email' => 'target@example.com',
            'password' => 'secret',
        ]);

        $response = $this
            ->actingAs($impersonator)
            ->withHeader('referer', '/admin')
            ->post(route('filament-authz.impersonate', ['userId' => $target->getKey()]), [
                'redirect_to' => '/admin',
            ]);

        $response->assertRedirect('/admin');

        expect(session(ImpersonateManager::SESSION_IMPERSONATOR_ID))->toBe($impersonator->getAuthIdentifier())
            ->and(session(ImpersonateManager::SESSION_IMPERSONATOR_GUARD))->toBe('web')
            ->and(session(ImpersonateManager::SESSION_IMPERSONATED_GUARD))->toBe('web')
            ->and(session(ImpersonateManager::SESSION_BACK_TO))->toBe('/admin')
            ->and(Auth::guard('web')->id())->toBe($target->getAuthIdentifier());
    });

    it('denies direct route impersonation for users without impersonation capabilities', function (): void {
        config()->set('auth.providers.users.model', ImpersonationPlainUser::class);

        $impersonator = ImpersonationPlainUser::query()->create([
            'name' => 'Plain Impersonator',
            'email' => 'plain-impersonator@example.com',
            'password' => 'secret',
        ]);

        $target = ImpersonationPlainUser::query()->create([
            'name' => 'Plain Target',
            'email' => 'plain-target@example.com',
            'password' => 'secret',
        ]);

        $response = $this
            ->actingAs($impersonator)
            ->post(route('filament-authz.impersonate', ['userId' => $target->getKey()]), [
                'redirect_to' => '/',
            ]);

        $response->assertForbidden();

        expect(session()->has(ImpersonateManager::SESSION_IMPERSONATOR_ID))->toBeFalse()
            ->and(Auth::guard('web')->id())->toBe($impersonator->getAuthIdentifier());
    });

    it('allows direct route impersonation when custom canImpersonate returns true', function (): void {
        config()->set('auth.providers.users.model', ImpersonationCustomUser::class);

        $impersonator = ImpersonationCustomUser::query()->create([
            'name' => 'Custom Impersonator',
            'email' => 'custom-impersonator@example.com',
            'password' => 'secret',
        ]);

        $target = ImpersonationCustomUser::query()->create([
            'name' => 'Custom Target',
            'email' => 'custom-target@example.com',
            'password' => 'secret',
        ]);

        $response = $this
            ->actingAs($impersonator)
            ->withHeader('referer', '/admin')
            ->post(route('filament-authz.impersonate', ['userId' => $target->getKey()]), [
                'redirect_to' => '/admin',
            ]);

        $response->assertRedirect('/admin');

        expect(session(ImpersonateManager::SESSION_IMPERSONATOR_ID))->toBe($impersonator->getAuthIdentifier())
            ->and(Auth::guard('web')->id())->toBe($target->getAuthIdentifier());
    });

    it('only allows leaving impersonation via post', function (): void {
        $response = $this->get(route('filament-authz.impersonate.leave'));

        $response->assertStatus(405);
    });

    it('restores the impersonator when leaving through the route', function (): void {
        $superAdminRole = Role::findOrCreate((string) config('authz.super_admin_role'), 'web');

        $impersonator = User::query()->create([
            'name' => 'Leave Impersonator',
            'email' => 'leave-impersonator@example.com',
            'password' => 'secret',
        ]);
        $impersonator->assignRole($superAdminRole);

        $target = User::query()->create([
            'name' => 'Leave Target',
            'email' => 'leave-target@example.com',
            'password' => 'secret',
        ]);

        $this
            ->actingAs($impersonator)
            ->withHeader('referer', '/admin')
            ->post(route('filament-authz.impersonate', ['userId' => $target->getKey()]), [
                'redirect_to' => '/admin',
            ])
            ->assertRedirect('/admin');

        $leaveResponse = $this->post(route('filament-authz.impersonate.leave'));

        $leaveResponse->assertRedirect('/admin');

        expect(session()->has(ImpersonateManager::SESSION_IMPERSONATOR_ID))->toBeFalse()
            ->and(session()->has(ImpersonateManager::SESSION_IMPERSONATOR_GUARD))->toBeFalse()
            ->and(session()->has(ImpersonateManager::SESSION_IMPERSONATED_GUARD))->toBeFalse()
            ->and(Auth::guard('web')->id())->toBe($impersonator->getAuthIdentifier());
    });

    it('sanitizes poisoned leave redirect targets to root path', function (): void {
        $impersonator = User::query()->create([
            'name' => 'Poisoned Leave Impersonator',
            'email' => 'poisoned-leave-impersonator@example.com',
            'password' => 'secret',
        ]);

        $target = User::query()->create([
            'name' => 'Poisoned Leave Target',
            'email' => 'poisoned-leave-target@example.com',
            'password' => 'secret',
        ]);

        $this->actingAs($target);

        session()->put(ImpersonateManager::SESSION_IMPERSONATOR_ID, $impersonator->getAuthIdentifier());
        session()->put(ImpersonateManager::SESSION_IMPERSONATOR_GUARD, 'web');
        session()->put(ImpersonateManager::SESSION_IMPERSONATED_GUARD, 'web');
        session()->put(ImpersonateManager::SESSION_BACK_TO, 'https://evil.example/owned');

        $response = $this->post(route('filament-authz.impersonate.leave'));

        $response->assertRedirect('/');
    });

    it('stores password hash under impersonated and restored guard keys', function (): void {
        config()->set('auth.guards.admin', [
            'driver' => 'authz-session',
            'provider' => 'users',
        ]);
        config()->set('auth.defaults.guard', 'admin');

        $superAdminRole = Role::findOrCreate((string) config('authz.super_admin_role'), 'web');

        $impersonator = User::query()->create([
            'name' => 'Guard A Impersonator',
            'email' => 'guard-a-impersonator@example.com',
            'password' => 'secret',
        ]);
        $impersonator->assignRole($superAdminRole);

        $target = User::query()->create([
            'name' => 'Guard B Target',
            'email' => 'guard-b-target@example.com',
            'password' => 'secret',
        ]);

        $this->actingAs($impersonator, 'web');

        $manager = app(ImpersonateManager::class);

        expect($manager->take($impersonator, $target, 'admin', '/admin'))->toBeTrue()
            ->and(session()->has('password_hash_admin'))->toBeTrue();

        session()->forget('password_hash_web');

        expect($manager->leave())->toBeTrue()
            ->and(session()->has('password_hash_web'))->toBeTrue()
            ->and(session()->has('password_hash_admin'))->toBeFalse();
    });

    it('restores the actor and clears session state when impersonation fails', function (): void {
        $impersonator = User::query()->create([
            'name' => 'Failed Impersonator',
            'email' => 'failed-impersonator@example.com',
            'password' => 'secret',
        ]);

        $target = User::query()->create([
            'name' => 'Failed Target',
            'email' => 'failed-target@example.com',
            'password' => 'secret',
        ]);

        $this->actingAs($impersonator, 'web');

        $manager = app(ImpersonateManager::class);

        expect($manager->take($impersonator, $target, 'missing-guard'))->toBeFalse()
            ->and($manager->isImpersonating())->toBeFalse()
            ->and(Auth::guard('web')->id())->toBe($impersonator->getAuthIdentifier())
            ->and(session()->has(ImpersonateManager::SESSION_IMPERSONATOR_GUARD))->toBeFalse()
            ->and(session()->has(ImpersonateManager::SESSION_IMPERSONATED_GUARD))->toBeFalse()
            ->and(session()->has(ImpersonateManager::SESSION_BACK_TO))->toBeFalse();
    });

    it('redirects guests to the Filament panel login url and returns 401 for json requests when no login route exists', function (): void {
        expect(Route::has('login'))->toBeFalse();

        $panel = Filament::getCurrentOrDefaultPanel();
        expect($panel)->not->toBeNull();
        expect($panel->hasLogin())->toBeTrue();

        withFilamentMissingLoginRedirect(function () use ($panel): void {
            $this->post(route('filament-authz.impersonate.leave'))
                ->assertRedirect($panel->getLoginUrl());

            $this->postJson(route('filament-authz.impersonate.leave'))
                ->assertUnauthorized();
        });
    });

    it('returns 401 cleanly for guests when neither panel login nor login route exists', function (): void {
        expect(Route::has('login'))->toBeFalse();

        $registry = app(PanelRegistry::class);
        $panelsProperty = new ReflectionProperty($registry, 'panels');
        $previousPanels = $panelsProperty->getValue($registry);
        $previousPanel = Filament::getCurrentPanel();
        $panelsProperty->setValue($registry, []);
        Filament::setCurrentPanel(null);

        try {
            withFilamentMissingLoginRedirect(function (): void {
                $this->post(route('filament-authz.impersonate.leave'))
                    ->assertUnauthorized();
            });
        } finally {
            $panelsProperty->setValue($registry, $previousPanels);
            Filament::setCurrentPanel($previousPanel);
        }
    });

    it('allows an impersonated user without panel access to leave impersonation', function (): void {
        config()->set('auth.providers.users.model', ImpersonationDeniedPanelUser::class);

        $panel = Filament::getCurrentOrDefaultPanel();
        expect($panel)->not->toBeNull();

        $admin = ImpersonationCustomUser::query()->create([
            'name' => 'Panel Admin',
            'email' => 'panel-admin@example.com',
            'password' => 'secret',
        ]);

        $nonPanelUser = ImpersonationDeniedPanelUser::query()->create([
            'name' => 'No Panel User',
            'email' => 'no-panel-user@example.com',
            'password' => 'secret',
        ]);

        expect($nonPanelUser->canAccessPanel($panel))->toBeFalse();

        $this->actingAs($nonPanelUser, 'web');
        session()->put(ImpersonateManager::SESSION_IMPERSONATOR_ID, $admin->getAuthIdentifier());
        session()->put(ImpersonateManager::SESSION_IMPERSONATOR_GUARD, 'web');
        session()->put(ImpersonateManager::SESSION_IMPERSONATED_GUARD, 'web');
        session()->put(ImpersonateManager::SESSION_BACK_TO, '/admin');

        $this->post(route('filament-authz.impersonate.leave'))
            ->assertRedirect('/admin');

        expect(session()->has(ImpersonateManager::SESSION_IMPERSONATOR_ID))->toBeFalse()
            ->and(Auth::guard('web')->id())->toBe($admin->getAuthIdentifier());
    });

    it('supports cross-guard impersonation from the panel guard and rejects web-only users on start', function (): void {
        config()->set('auth.guards.admin', [
            'driver' => 'authz-session',
            'provider' => 'users',
        ]);
        config()->set('authz.impersonate.guard', 'web');

        $panel = Filament::getCurrentOrDefaultPanel();
        expect($panel)->not->toBeNull();
        $previousGuard = $panel->getAuthGuard();
        $panel->authGuard('admin');

        try {
            $superAdminRole = Role::findOrCreate((string) config('authz.super_admin_role'), 'web');

            $admin = User::query()->create([
                'name' => 'Cross Guard Admin',
                'email' => 'cross-guard-admin@example.com',
                'password' => 'secret',
            ]);
            $admin->assignRole($superAdminRole);

            $target = User::query()->create([
                'name' => 'Cross Guard Web User',
                'email' => 'cross-guard-web@example.com',
                'password' => 'secret',
            ]);

            $this->actingAs($target, 'web')
                ->postJson(route('filament-authz.impersonate', ['userId' => $target->getKey()]))
                ->assertUnauthorized();

            Auth::forgetGuards();

            $this->actingAs($admin, 'admin')
                ->withHeader('referer', '/admin')
                ->post(route('filament-authz.impersonate', ['userId' => $target->getKey()]), [
                    'redirect_to' => '/',
                ])
                ->assertRedirect('/');

            expect(session(ImpersonateManager::SESSION_IMPERSONATOR_GUARD))->toBe('admin')
                ->and(session(ImpersonateManager::SESSION_IMPERSONATED_GUARD))->toBe('web')
                ->and(Auth::guard('web')->id())->toBe($target->getAuthIdentifier());

            $this->post(route('filament-authz.impersonate.leave'))
                ->assertRedirect('/admin');

            expect(session()->has(ImpersonateManager::SESSION_IMPERSONATOR_ID))->toBeFalse()
                ->and(Auth::guard('admin')->id())->toBe($admin->getAuthIdentifier());
        } finally {
            $panel->authGuard($previousGuard);
        }
    });

    it('returns 404 when impersonation is disabled in config', function (): void {
        config()->set('filament-authz.impersonate.enabled', false);

        $user = User::query()->create([
            'name' => 'Disabled Admin',
            'email' => 'disabled-admin@example.com',
            'password' => 'secret',
        ]);

        $target = User::query()->create([
            'name' => 'Disabled Target',
            'email' => 'disabled-target@example.com',
            'password' => 'secret',
        ]);

        $this->actingAs($user, 'web')
            ->post(route('filament-authz.impersonate', ['userId' => $target->getKey()]))
            ->assertNotFound();
    });

    it('applies configured impersonation middleware when routes are loaded', function (): void {
        $previous = config('filament-authz.impersonate.middleware');
        $routeFile = dirname(__DIR__, 4) . '/packages/filament-authz/routes/web.php';
        $routes = app('router')->getRoutes();

        try {
            config()->set('filament-authz.impersonate.middleware', ['web', 'custom-impersonation-auth']);
            require $routeFile;
            $routes->refreshNameLookups();

            expect($routes->getByName('filament-authz.impersonate')?->middleware())
                ->toBe(['web', 'custom-impersonation-auth'])
                ->and($routes->getByName('filament-authz.impersonate.leave')?->middleware())
                ->toBe(['web', 'custom-impersonation-auth']);
        } finally {
            config()->set('filament-authz.impersonate.middleware', $previous);
            require $routeFile;
            $routes->refreshNameLookups();
        }

        expect($routes->getByName('filament-authz.impersonate')?->middleware())
            ->toBe(['web', AuthenticateImpersonation::class]);
    });
});
