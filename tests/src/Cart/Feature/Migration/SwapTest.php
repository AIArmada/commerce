<?php

declare(strict_types=1);

use AIArmada\Cart\CartManager;
use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Facades\Cart;
use AIArmada\Cart\Features\GuestMigration\Services\CartMigrationService;
use AIArmada\Cart\Features\LiveCart\Persistence\DatabaseStorage;
use AIArmada\Cart\Storage\CartRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Test cart swap functionality.
 *
 * This tests the cart swap feature that transfers cart ownership from
 * old identifier to new identifier, ensuring the new identifier gets
 * an active cart to prevent abandonment.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    $connection = app('db')->connection();
    $connection->getSchemaBuilder()->dropIfExists('carts_swap_test');
    $connection->getSchemaBuilder()->create('carts_swap_test', function ($table): void {
        $table->uuid('id')->primary();
        $table->string('identifier')->index();
        $table->string('owner_type')->nullable();
        $table->string('owner_id')->nullable();
        $table->string('owner_scope')->default('global');
        $table->string('instance')->default('default')->index();
        $table->longText('items')->nullable();
        $table->longText('conditions')->nullable();
        $table->longText('metadata')->nullable();
        $table->bigInteger('version')->default(1)->index()->comment('Version number for optimistic locking');
        $table->timestamp('expires_at')->nullable()->index();
        $table->timestamps();
        $table->unique(['owner_scope', 'identifier', 'instance']);
    });

    $this->storage = new DatabaseStorage($connection, 'carts_swap_test');
    $this->cartMigration = new CartMigrationService([], $this->storage);
});

afterEach(function (): void {
    $connection = app('db')->connection();
    $connection->getSchemaBuilder()->dropIfExists('carts_swap_test');
});

it('refuses to swap when the target identifier already holds a cart', function (): void {
    $storage = $this->storage;

    $guestItems = [
        'guest-product-1' => [
            'id' => 'guest-product-1',
            'name' => 'Guest Product 1',
            'price' => 1000,
            'quantity' => 2,
            'attributes' => ['color' => 'red'],
            'conditions' => [],
        ],
    ];

    $userItems = [
        'user-product-1' => [
            'id' => 'user-product-1',
            'name' => 'User Product 1',
            'price' => 2500,
            'quantity' => 1,
            'attributes' => ['size' => 'large'],
            'conditions' => [],
        ],
    ];

    $userConditions = [
        'user_discount' => [
            'name' => 'user_discount',
            'type' => 'discount',
            'target' => 'cart@cart_subtotal/aggregate',
            'target_definition' => conditionTargetDefinition('cart@cart_subtotal/aggregate'),
            'target_definition' => ConditionTarget::from('cart@cart_subtotal/aggregate')->toArray(),
            'value' => '15%',
        ],
    ];

    $storage->putBoth('guest_session_123', 'default', $guestItems, [], CartRevision::none());
    $storage->putBoth('user_42', 'default', $userItems, $userConditions, CartRevision::none());
    expect($storage->getItems('guest_session_123', 'default'))->toHaveCount(1);
    expect($storage->getItems('user_42', 'default'))->toHaveCount(1);

    $result = $this->cartMigration->swap('guest_session_123', 'user_42', 'default');
    expect($result)->toBeFalse();

    $guestItemsAfter = $storage->getItems('guest_session_123', 'default');
    expect($guestItemsAfter)->toEqual($guestItems);

    $userItemsAfter = $storage->getItems('user_42', 'default');
    $userConditionsAfter = $storage->getConditions('user_42', 'default');

    expect($userItemsAfter)->toEqual($userItems);
    expect($userConditionsAfter)->toEqual($userConditions);
});

it('transfers source cart when target cart does not exist', function (): void {
    $storage = $this->storage;

    $guestItems = [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Test Product 1',
            'price' => 1000,
            'quantity' => 2,
            'attributes' => ['color' => 'red'],
            'conditions' => [],
        ],
        'product-2' => [
            'id' => 'product-2',
            'name' => 'Test Product 2',
            'price' => 1500,
            'quantity' => 1,
            'attributes' => ['size' => 'large'],
            'conditions' => [],
        ],
    ];

    $guestConditions = [
        'discount' => [
            'name' => 'discount',
            'type' => 'discount',
            'target' => 'cart@cart_subtotal/aggregate',
            'target_definition' => conditionTargetDefinition('cart@cart_subtotal/aggregate'),
            'target_definition' => ConditionTarget::from('cart@cart_subtotal/aggregate')->toArray(),
            'value' => '10%',
        ],
    ];

    $storage->putBoth('guest_session_123', 'default', $guestItems, $guestConditions, CartRevision::none());
    expect($storage->getItems('guest_session_123', 'default'))->toHaveCount(2);
    expect($storage->getItems('user_42', 'default'))->toBeEmpty();

    $result = $this->cartMigration->swap('guest_session_123', 'user_42', 'default');
    expect($result)->toBeTrue();

    $guestItemsAfter = $storage->getItems('guest_session_123', 'default');
    $guestConditionsAfter = $storage->getConditions('guest_session_123', 'default');
    expect($guestItemsAfter)->toBeEmpty();
    expect($guestConditionsAfter)->toBeEmpty();

    $userItemsAfter = $storage->getItems('user_42', 'default');
    $userConditionsAfter = $storage->getConditions('user_42', 'default');
    expect($userItemsAfter)->toHaveCount(2);
    expect($userConditionsAfter)->toHaveCount(1);

    expect($userItemsAfter['product-1'])->toEqual($guestItems['product-1']);
    expect($userItemsAfter['product-2'])->toEqual($guestItems['product-2']);
    expect($userConditionsAfter['discount'])->toEqual($guestConditions['discount']);
});

it('swaps even when source cart is empty', function (): void {
    $storage = $this->storage;

    $storage->putBoth('guest_session_empty', 'default', [], [], CartRevision::none());
    expect($storage->has('guest_session_empty', 'default'))->toBeTrue();
    expect($storage->getItems('guest_session_empty', 'default'))->toBeEmpty();

    $result = $this->cartMigration->swap('guest_session_empty', 'user_empty', 'default');
    expect($result)->toBeTrue();

    expect($storage->has('guest_session_empty', 'default'))->toBeFalse();
    expect($storage->has('user_empty', 'default'))->toBeTrue();
    expect($storage->getItems('user_empty', 'default'))->toBeEmpty();
});

it('returns false when swapping non-existent cart', function (): void {
    $connection = app('db')->connection();
    $connection->getSchemaBuilder()->dropIfExists('carts_swap_test_3');
    $connection->getSchemaBuilder()->create('carts_swap_test_3', function ($table): void {
        $table->uuid('id')->primary();
        $table->string('identifier')->index();
        $table->string('owner_type')->nullable();
        $table->string('owner_id')->nullable();
        $table->string('owner_scope')->default('global');
        $table->string('instance')->default('default')->index();
        $table->longText('items')->nullable();
        $table->longText('conditions')->nullable();
        $table->longText('metadata')->nullable();
        $table->timestamp('expires_at')->nullable()->index();
        $table->timestamps();
        $table->unique(['owner_scope', 'identifier', 'instance']);
    });

    $storage = new DatabaseStorage($connection, 'carts_swap_test_3');
    $migration = new CartMigrationService;

    $result = $migration->swap('non_existent_session', 'user_42', 'default');
    expect($result)->toBeFalse();
});

it('can swap cart ownership for specific instances', function (): void {
    $storage = $this->storage;

    $wishlistItems = [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Wishlist Product',
            'price' => 2000,
            'quantity' => 1,
            'attributes' => [],
            'conditions' => [],
        ],
    ];

    $storage->putBoth('guest_session_456', 'wishlist', $wishlistItems, [], CartRevision::none());
    $guestWishlistBefore = $storage->getItems('guest_session_456', 'wishlist');
    expect($guestWishlistBefore)->toHaveCount(1);

    $result = $this->cartMigration->swap('guest_session_456', 'user_99', 'wishlist');
    expect($result)->toBeTrue();

    $guestWishlistAfter = $storage->getItems('guest_session_456', 'wishlist');
    expect($guestWishlistAfter)->toBeEmpty();

    $userWishlistAfter = $storage->getItems('user_99', 'wishlist');
    expect($userWishlistAfter)->toHaveCount(1);
    expect($userWishlistAfter['product-1'])->toEqual($wishlistItems['product-1']);
});

it('can swap through cart facade', function (): void {
    $storage = $this->storage;

    $guestItems = [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Facade Test Product',
            'price' => 2500,
            'quantity' => 3,
            'attributes' => [],
            'conditions' => [],
        ],
    ];

    $storage->putBoth('guest_session_facade', 'default', $guestItems, [], CartRevision::none());
    $cartManager = new CartManager($storage);

    expect($storage->getItems('guest_session_facade', 'default'))->toHaveCount(1);

    $result = $cartManager->swap('guest_session_facade', 'user_facade', 'default');
    expect($result)->toBeTrue();

    expect($storage->getItems('guest_session_facade', 'default'))->toBeEmpty();
    expect($storage->getItems('user_facade', 'default'))->toHaveCount(1);
});

it('invalidates cached carts after swapping identifiers', function (): void {
    $cartManager = new CartManager($this->storage);
    $cartManager->setIdentifier('guest_session_cached');
    $cartManager->add('product-1', 'Cached Product', 25.00, 1);

    $cartId = $cartManager->getId();
    expect($cartId)->not->toBeNull();

    $cachedCart = $cartManager->getById($cartId);

    expect($cachedCart)->not->toBeNull()
        ->and($cachedCart?->getIdentifier())->toBe('guest_session_cached');

    $result = $cartManager->swap('guest_session_cached', 'user_cached', 'default');

    expect($result)->toBeTrue();

    $swappedCart = $cartManager->getById($cartId);

    expect($swappedCart)->not->toBeNull()
        ->and($swappedCart)->not->toBe($cachedCart)
        ->and($swappedCart?->getIdentifier())->toBe('user_cached')
        ->and($swappedCart?->get('product-1'))->not->toBeNull();
});

it('can swap guest cart using convenience method', function (): void {
    $storage = $this->storage;

    $guestItems = [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Convenience Test Product',
            'price' => 1250,
            'quantity' => 2,
            'attributes' => [],
            'conditions' => [],
        ],
    ];

    $storage->putBoth('guest_session_conv', 'default', $guestItems, [], CartRevision::none());
    expect($storage->getItems('guest_session_conv', 'default'))->toHaveCount(1);

    $result = $this->cartMigration->swapGuestCartToUser(999, 'default', 'guest_session_conv');
    expect($result)->toBeTrue();

    expect($storage->getItems('guest_session_conv', 'default'))->toBeEmpty();
    expect($storage->getItems('999', 'default'))->toHaveCount(1);

    $userItems = $storage->getItems('999', 'default');
    expect($userItems['product-1']['name'])->toBe('Convenience Test Product');
});

it('swaps a guest cart to the exact UUID user key', function (): void {
    $storage = $this->storage;
    $uuid = '019a1234-5b6c-7d8e-9f01-23456789abcd';

    $storage->putBoth('guest_session_uuid', 'default', [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'UUID Swap Product',
            'price' => 1999,
            'quantity' => 1,
            'attributes' => [],
            'conditions' => [],
        ],
    ], [], CartRevision::none());

    $result = $this->cartMigration->swapGuestCartToUser($uuid, 'default', 'guest_session_uuid');

    expect($result)->toBeTrue()
        ->and($storage->getItems($uuid, 'default'))->toHaveCount(1)
        ->and($storage->getItems('019', 'default'))->toBeEmpty()
        ->and($storage->getItems('19', 'default'))->toBeEmpty()
        ->and($storage->getItems('guest_session_uuid', 'default'))->toBeEmpty();
});

it('rejects an empty user key when swapping instead of creating a truncated identity', function (): void {
    $storage = $this->storage;

    $storage->putBoth('guest_session_empty_key', 'default', [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Empty Key Product',
            'price' => 999,
            'quantity' => 1,
            'attributes' => [],
            'conditions' => [],
        ],
    ], [], CartRevision::none());

    expect(fn () => $this->cartMigration->swapGuestCartToUser('', 'default', 'guest_session_empty_key'))
        ->toThrow(InvalidArgumentException::class);

    expect($storage->getItems('guest_session_empty_key', 'default'))->toHaveCount(1)
        ->and($storage->getItems('', 'default'))->toBeEmpty();
});
