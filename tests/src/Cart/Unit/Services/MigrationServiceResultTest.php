<?php

declare(strict_types=1);

use AIArmada\Cart\Features\GuestMigration\Actions\MigrateCartOnLoginAction;
use AIArmada\Cart\Features\GuestMigration\Actions\MigrateGuestCartToUserAction;
use AIArmada\Cart\Features\GuestMigration\Services\CartMergeStrategyRegistry;
use AIArmada\Cart\Features\GuestMigration\Services\CartMigrationService;
use AIArmada\Cart\Services\CartFactory;
use AIArmada\Cart\Storage\CartRevision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Tests\Support\Cart\InMemoryStorage;

it('returns detailed result object when migrating for user succeeds', function (): void {
    config(['cart.events' => false]);

    $user = 123;

    $storage = new InMemoryStorage;
    $storage->putItems('session-id', 'default', [
        'item-1' => ['quantity' => 2],
        'item-2' => ['quantity' => 3],
    ], CartRevision::none());

    $registry = new CartMergeStrategyRegistry;
    $registry->registerBuiltIns();
    $action = new MigrateGuestCartToUserAction($registry, app(CartFactory::class), storage: $storage);
    $service = new CartMigrationService([], $storage, $action);

    $result = $service->migrateGuestCartForUser($user, 'default', 'session-id');

    expect($result->success)->toBeTrue();
    expect($result->itemsMerged)->toBe(5);
    expect($result->conflicts)->toBeInstanceOf(Collection::class);
    expect($result->message)->toBe('Cart migration completed successfully');
});

it('returns failure result object when no items to migrate', function (): void {
    config(['cart.events' => false]);

    $user = 123;

    $registry = new CartMergeStrategyRegistry;
    $registry->registerBuiltIns();
    $service = new CartMigrationService(
        migrationAction: new MigrateGuestCartToUserAction($registry, app(CartFactory::class)),
    );

    $result = $service->migrateGuestCartForUser($user, 'default', 'session-id');

    expect($result->success)->toBeFalse();
    expect($result->itemsMerged)->toBe(0);
    expect($result->conflicts)->toBeInstanceOf(Collection::class);
    expect($result->message)->toBe('No items to migrate');
});

it('rejects an empty user key instead of migrating into a truncated identity', function (): void {
    config(['cart.events' => false]);

    $storage = new InMemoryStorage;
    $storage->putItems('session-id', 'default', [
        'item-1' => ['quantity' => 1],
    ], CartRevision::none());

    $registry = new CartMergeStrategyRegistry;
    $registry->registerBuiltIns();
    $service = new CartMigrationService([], $storage, new MigrateGuestCartToUserAction($registry, app(CartFactory::class), storage: $storage));

    expect(fn () => $service->migrateGuestCartToUser('', 'default', 'session-id'))
        ->toThrow(InvalidArgumentException::class);
});

it('returns a clear failure when the user model has no ID', function (): void {
    config(['cart.events' => false]);

    $storage = new InMemoryStorage;
    $storage->putItems('session-id', 'default', [
        'item-1' => ['quantity' => 1],
    ], CartRevision::none());

    $registry = new CartMergeStrategyRegistry;
    $registry->registerBuiltIns();
    $service = new CartMigrationService([], $storage, new MigrateGuestCartToUserAction($registry, app(CartFactory::class), storage: $storage));

    $result = $service->migrateGuestCartForUser(new class extends Model {}, 'default', 'session-id');

    expect($result->success)->toBeFalse()
        ->and($result->itemsMerged)->toBe(0)
        ->and($result->message)->toBe('Cannot migrate cart: the user has no usable ID.');
});

it('fails clearly in login migration when the user has no usable ID', function (): void {
    $registry = new CartMergeStrategyRegistry;
    $registry->registerBuiltIns();
    $action = new MigrateCartOnLoginAction(new MigrateGuestCartToUserAction($registry, app(CartFactory::class)));

    $result = $action->execute(new class {}, 'default', 'session-id');

    expect($result['success'])->toBeFalse()
        ->and($result['itemsMerged'])->toBe(0)
        ->and($result['message'])->toBe('Cannot migrate cart: the user has no usable ID.');
});

it('uses an explicit named merge strategy instead of the configured default', function (): void {
    config(['cart.events' => false, 'cart.migration.merge_strategy' => 'add_quantities']);

    $storage = new InMemoryStorage;
    $storage->putItems('guest', 'default', ['item-1' => ['quantity' => 2]], CartRevision::none());
    $storage->putItems('user', 'default', ['item-1' => ['quantity' => 5]], CartRevision::none());

    $registry = new CartMergeStrategyRegistry;
    $registry->registerBuiltIns();
    $action = new MigrateGuestCartToUserAction($registry, app(CartFactory::class), storage: $storage);

    expect($action->execute('user', 'default', 'guest', strategyName: 'keep_highest_quantity'))->toBeTrue();
    expect($storage->getItems('user', 'default')['item-1']['quantity'])->toBe(5);
});

it('isolates fluent merge strategy selection across migration action instances', function (): void {
    config(['cart.events' => false, 'cart.migration.merge_strategy' => 'add_quantities']);

    $storage = new InMemoryStorage;

    foreach (['one', 'two', 'three'] as $suffix) {
        $storage->putItems('guest-' . $suffix, 'default', ['item-1' => ['quantity' => 2]], CartRevision::none());
        $storage->putItems('user-' . $suffix, 'default', ['item-1' => ['quantity' => 5]], CartRevision::none());
    }

    $registry = new CartMergeStrategyRegistry;
    $registry->registerBuiltIns();
    $original = new MigrateGuestCartToUserAction($registry, app(CartFactory::class), storage: $storage);
    $highest = $original->withMergeStrategy($registry->resolveFromConfig('keep_highest_quantity'));
    $replacement = $highest->withMergeStrategy($registry->resolveFromConfig('replace_with_guest'));

    expect($highest)->not->toBe($original)
        ->and($replacement)->not->toBe($highest)
        ->and($highest->execute('user-one', 'default', 'guest-one'))->toBeTrue()
        ->and($replacement->execute('user-two', 'default', 'guest-two'))->toBeTrue()
        ->and($original->execute('user-three', 'default', 'guest-three'))->toBeTrue()
        ->and($storage->getItems('user-one', 'default')['item-1']['quantity'])->toBe(5)
        ->and($storage->getItems('user-two', 'default')['item-1']['quantity'])->toBe(2)
        ->and($storage->getItems('user-three', 'default')['item-1']['quantity'])->toBe(7);
});

it('isolates fluent login merge strategies without mutating the original action', function (): void {
    config(['cart.events' => false, 'cart.migration.merge_strategy' => 'add_quantities']);

    $storage = new InMemoryStorage;

    foreach (['one', 'two', 'three'] as $suffix) {
        $storage->putItems('guest-' . $suffix, 'default', ['item-1' => ['quantity' => 2]], CartRevision::none());
        $storage->putItems('user-' . $suffix, 'default', ['item-1' => ['quantity' => 5]], CartRevision::none());
    }

    $registry = new CartMergeStrategyRegistry;
    $registry->registerBuiltIns();
    $original = new MigrateCartOnLoginAction(new MigrateGuestCartToUserAction($registry, app(CartFactory::class), storage: $storage));
    $highest = $original->withMergeStrategy($registry->resolveFromConfig('keep_highest_quantity'));
    $replacement = $highest->withMergeStrategy($registry->resolveFromConfig('replace_with_guest'));

    expect($highest)->not->toBe($original)
        ->and($replacement)->not->toBe($highest)
        ->and($highest->execute('user-one', 'default', 'guest-one')['success'])->toBeTrue()
        ->and($replacement->execute('user-two', 'default', 'guest-two')['success'])->toBeTrue()
        ->and($original->execute('user-three', 'default', 'guest-three')['success'])->toBeTrue()
        ->and($storage->getItems('user-one', 'default')['item-1']['quantity'])->toBe(5)
        ->and($storage->getItems('user-two', 'default')['item-1']['quantity'])->toBe(2)
        ->and($storage->getItems('user-three', 'default')['item-1']['quantity'])->toBe(7);
});
