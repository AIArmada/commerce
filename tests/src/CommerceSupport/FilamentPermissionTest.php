<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\Process\Process;

it('defers standalone authorization to the host gate without a super-admin bypass', function (): void {
    $process = new Process([PHP_BINARY, '-r', <<<'PHP'
        $loader = require 'vendor/autoload.php';
        $loader->unregister();
        spl_autoload_register(static function (string $class) use ($loader): void {
            if (! str_starts_with($class, 'AIArmada\\Authz\\')) {
                $loader->loadClass($class);
            }
        });

        $app = new Illuminate\Container\Container;
        Illuminate\Container\Container::setInstance($app);
        $app->instance('config', new Illuminate\Config\Repository([
            'authz' => ['super_admin_role' => 'Super Admin'],
        ]));
        $registrar = Mockery::mock(Spatie\Permission\PermissionRegistrar::class);
        $registrar->teams = true;
        $app->instance(Spatie\Permission\PermissionRegistrar::class, $registrar);

        $user = new class implements Illuminate\Contracts\Auth\Access\Authorizable
        {
            public bool $assigned = true;

            public bool $allowed = false;

            public int $roleChecks = 0;

            public function can(mixed $abilities, mixed $arguments = []): bool
            {
                return $this->allowed;
            }

            public function hasRole(string $role): bool
            {
                $this->roleChecks++;

                return $this->assigned && $role === 'Super Admin';
            }
        };

        if (class_exists(AIArmada\Authz\Support\UserRoleChecker::class)) {
            throw new RuntimeException('Authz must be absent for the standalone regression.');
        }

        $check = static fn (): bool => AIArmada\CommerceSupport\Support\FilamentPermission::hasAbilityFor($user, 'test-ability');

        $denied = $check();
        $user->allowed = true;
        $granted = $check();
        $user->allowed = false;
        $revoked = $check();

        if ($denied !== false || $granted !== true || $revoked !== false || $user->roleChecks !== 0 || $registrar->teams !== true) {
            throw new RuntimeException('Standalone authorization must respect the host ability without bypassing or mutating team scope.');
        }
        PHP,
    ], dirname(__DIR__, 3));

    $process->mustRun();

    expect($process->isSuccessful())->toBeTrue();
});

it('does not inherit default guard privileges in an unauthenticated panel', function (): void {
    $actor = User::factory()->create();
    $this->actingAs($actor);
    Gate::define('test-panel-ability', static fn (): bool => true);

    $guard = Mockery::mock(Guard::class);
    $guard->shouldReceive('user')->andReturn(null);
    Filament::shouldReceive('getCurrentPanel')->andReturn(Panel::make()->id('isolated'));
    Filament::shouldReceive('auth')->andReturn($guard);

    expect(FilamentPermission::hasAbility('test-panel-ability'))->toBeFalse();
});
