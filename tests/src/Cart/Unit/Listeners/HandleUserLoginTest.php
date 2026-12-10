<?php

declare(strict_types=1);

use AIArmada\Cart\Features\GuestMigration\Actions\MigrateCartOnLoginAction;
use AIArmada\Cart\Features\GuestMigration\Actions\MigrateGuestCartToUserAction;
use AIArmada\Cart\Features\GuestMigration\EntryPoints\Listeners\HandleUserLogin;
use AIArmada\Cart\Features\GuestMigration\EntryPoints\Listeners\HandleUserLoginAttempt;
use AIArmada\Cart\Features\GuestMigration\Services\CartMergeStrategyRegistry;
use AIArmada\Cart\Services\CartFactory;
use AIArmada\Cart\Storage\CartRevision;
use AIArmada\Cart\Storage\StorageInterface;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Container\Container;
use Tests\Support\Cart\InMemoryStorage;

function loginMigrationAction(InMemoryStorage $storage): MigrateCartOnLoginAction
{
    $registry = new CartMergeStrategyRegistry;
    $registry->registerBuiltIns();

    return new MigrateCartOnLoginAction(new MigrateGuestCartToUserAction($registry, app(CartFactory::class), storage: $storage));
}

describe('HandleUserLogin', function (): void {
    beforeEach(function (): void {
        config(['cart.events' => false]);
        session()->forget(HandleUserLoginAttempt::PRE_LOGIN_SESSION_KEY);
        session()->forget('cart_migration');
    });

    it('triggers migration action on login when a stashed session exists', function (): void {
        $user = (object) ['id' => 'customer-1', 'email' => 'test@example.com'];
        session()->put(HandleUserLoginAttempt::PRE_LOGIN_SESSION_KEY, 'old-session-123');

        $storage = new InMemoryStorage;
        $storage->putItems('old-session-123', 'default', ['item-1' => ['quantity' => 2]], CartRevision::none());

        $container = Mockery::mock(Container::class);
        $container->shouldReceive('make')->with(StorageInterface::class)->andReturn($storage)->once();

        $listener = new HandleUserLogin(loginMigrationAction($storage), $container);

        $listener->handle(new Login('web', $user, false));

        expect(session('cart_migration'))->toMatchArray([
            'items_merged' => 2,
            'has_conflicts' => false,
            'conflicts' => collect(),
            'message' => 'Cart migration completed successfully',
        ])->and(session(HandleUserLoginAttempt::PRE_LOGIN_SESSION_KEY))->toBeNull()
            ->and($storage->getItems('customer-1', 'default')['item-1']['quantity'])->toBe(2)
            ->and($storage->getItems('old-session-123', 'default'))->toBe([]);
    });

    it('does nothing when no session was stashed', function (): void {
        $user = (object) ['id' => 'customer-1', 'email' => 'test@example.com'];
        $storage = new InMemoryStorage;
        $storage->putItems('unrelated-session', 'default', ['item-1' => ['quantity' => 2]], CartRevision::none());

        $container = Mockery::mock(Container::class);
        $container->shouldNotReceive('make');

        $listener = new HandleUserLogin(loginMigrationAction($storage), $container);

        $listener->handle(new Login('web', $user, false));

        expect(session('cart_migration'))->toBeNull()
            ->and($storage->getItems('customer-1', 'default'))->toBe([])
            ->and($storage->getItems('unrelated-session', 'default')['item-1']['quantity'])->toBe(2);
    });

    it('migrates every discovered cart instance and aggregates item quantities', function (): void {
        $user = (object) ['id' => 'customer-2', 'email' => 'multi@example.com'];
        session()->put(HandleUserLoginAttempt::PRE_LOGIN_SESSION_KEY, 'multi-session');

        $storage = new InMemoryStorage;
        $storage->putItems('multi-session', 'default', ['item-1' => ['quantity' => 2]], CartRevision::none());
        $storage->putItems('multi-session', 'wishlist', ['item-2' => ['quantity' => 3]], CartRevision::none());

        $container = Mockery::mock(Container::class);
        $container->shouldReceive('make')->with(StorageInterface::class)->andReturn($storage)->once();

        $listener = new HandleUserLogin(loginMigrationAction($storage), $container);

        $listener->handle(new Login('web', $user, false));

        expect(session('cart_migration'))->toMatchArray([
            'items_merged' => 5,
            'has_conflicts' => false,
            'conflicts' => collect(),
            'message' => 'Cart migration completed successfully',
        ])->and($storage->getItems('customer-2', 'default')['item-1']['quantity'])->toBe(2)
            ->and($storage->getItems('customer-2', 'wishlist')['item-2']['quantity'])->toBe(3)
            ->and($storage->getItems('multi-session', 'default'))->toBe([])
            ->and($storage->getItems('multi-session', 'wishlist'))->toBe([]);
    });

    it('does not resolve storage while the listener is being constructed', function (): void {
        config()->set('cart.owner.enabled', true);

        $container = Mockery::mock(Container::class);
        $container->shouldNotReceive('make');

        $listener = new HandleUserLogin(
            loginMigrationAction(new InMemoryStorage),
            $container,
        );

        expect($listener)->toBeInstanceOf(HandleUserLogin::class);
    });
});
