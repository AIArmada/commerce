<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\GuestMigration;

use AIArmada\Cart\Features\GuestMigration\Actions\MigrateCartOnLoginAction;
use AIArmada\Cart\Features\GuestMigration\Actions\MigrateGuestCartToUserAction;
use AIArmada\Cart\Features\GuestMigration\EntryPoints\Listeners\HandleUserLogin;
use AIArmada\Cart\Features\GuestMigration\EntryPoints\Listeners\HandleUserLoginAttempt;
use AIArmada\Cart\Features\GuestMigration\Services\CartMergeStrategyRegistry;
use AIArmada\Cart\Features\GuestMigration\Services\CartMigrationService;
use AIArmada\Cart\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Cart\Services\CartFactory;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TickReceived;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->singleton(CartMergeStrategyRegistry::class, function (): CartMergeStrategyRegistry {
            $registry = new CartMergeStrategyRegistry;
            $registry->registerBuiltIns();

            return $registry;
        });

        $app->bind(MigrateGuestCartToUserAction::class, fn ($app) => new MigrateGuestCartToUserAction(
            storage: null,
            strategyRegistry: $app->make(CartMergeStrategyRegistry::class),
            cartFactory: $app->make(CartFactory::class),
        ));

        $app->bind(MigrateCartOnLoginAction::class, fn ($app) => new MigrateCartOnLoginAction(
            migrationAction: $app->make(MigrateGuestCartToUserAction::class),
        ));

        $app->scoped(CartMigrationService::class, fn ($app) => new CartMigrationService(
            config('cart.migration', []),
            migrationAction: $app->make(MigrateGuestCartToUserAction::class),
        ));
    }

    public function boot(Application $app): void
    {
        $resetMigrationService = static function (object $event): void {
            $application = $event->sandbox ?? app();
            $application->forgetInstance(CartMigrationService::class);
        };

        if (class_exists(RequestReceived::class)) {
            $app->make(Dispatcher::class)->listen(RequestReceived::class, $resetMigrationService);
        }

        if (class_exists(TaskReceived::class)) {
            $app->make(Dispatcher::class)->listen(TaskReceived::class, $resetMigrationService);
        }

        if (class_exists(TickReceived::class)) {
            $app->make(Dispatcher::class)->listen(TickReceived::class, $resetMigrationService);
        }

        if (! config('cart.migration.auto_migrate_on_login', true)) {
            return;
        }

        $dispatcher = $app->make(Dispatcher::class);
        $dispatcher->listen(Attempting::class, HandleUserLoginAttempt::class);
        $dispatcher->listen(Login::class, HandleUserLogin::class);
    }
}
