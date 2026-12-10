<?php

declare(strict_types=1);

use AIArmada\Cart\Events\CartMerged;
use AIArmada\Cart\Facades\Cart;
use AIArmada\Cart\Features\GuestMigration\Actions\MigrateCartOnLoginAction;
use AIArmada\Cart\Features\GuestMigration\Actions\MigrateGuestCartToUserAction;
use AIArmada\Cart\Features\GuestMigration\EntryPoints\Listeners\HandleUserLogin;
use AIArmada\Cart\Features\GuestMigration\EntryPoints\Listeners\HandleUserLoginAttempt;
use AIArmada\Cart\Features\GuestMigration\Services\CartMergeStrategyRegistry;
use AIArmada\Cart\Features\GuestMigration\Services\CartMigrationService;
use AIArmada\Cart\Features\LiveCart\Persistence\DatabaseStorage;
use AIArmada\Cart\Services\CartFactory;
use AIArmada\Cart\Storage\CartRevision;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Session;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->cartMigration = new CartMigrationService;

    $this->user = new class
    {
        public $id = 1;

        public $email = 'testuser@example.com';

        public function getAuthIdentifier()
        {
            return $this->id;
        }
    };
});

it('can migrate guest cart to user cart', function (): void {
    $connection = app('db')->connection();
    $connection->getSchemaBuilder()->dropIfExists('carts');
    $connection->getSchemaBuilder()->create('carts', function ($table): void {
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
        $table->timestamp('expired_at')->nullable();
        $table->timestamp('checked_out_at')->nullable();
        $table->timestamp('abandoned_at')->nullable();
        $table->uuid('merged_into_id')->nullable();
        $table->timestamps();
        $table->unique(['owner_scope', 'identifier', 'instance']);
    });

    $storage = new DatabaseStorage($connection);
    $guestSessionId = session()->getId();
    $cart = new AIArmada\Cart\Cart($storage, $guestSessionId);

    $cart->add('product-1', 'Test Product 1', 10.00, 2);
    $cart->add('product-2', 'Test Product 2', 15.00, 1);

    $guestCount = $cart->count();
    expect($guestCount)->toBe(3);

    $userItems = $storage->getItems('1', 'default');
    $userCount = array_sum(array_column($userItems, 'quantity'));
    expect($userCount)->toBe(0);

    $guestSessionId = session()->getId();

    $result = $this->cartMigration->migrateGuestCartToUser(1, 'default', $guestSessionId);

    expect($result)->toBeTrue();

    $guestCountAfter = $cart->count();
    expect($guestCountAfter)->toBe(0);

    $userItemsAfter = $storage->getItems('1', 'default');
    $userCountAfter = array_sum(array_column($userItemsAfter, 'quantity'));
    expect($userCountAfter)->toBe(3);

    expect($userItemsAfter)->toHaveCount(2);
    expect($userItemsAfter['product-1']['name'])->toBe('Test Product 1');
    expect($userItemsAfter['product-1']['quantity'])->toBe(2);
});

it('can handle merge conflicts with add quantities strategy', function (): void {
    session(['id' => 'guest_session_456']);
    Cart::add('product-1', 'Test Product', 10.00, 2);

    $storage = Cart::storage();
    $userExistingItems = [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Test Product',
            'price' => 1000,
            'quantity' => 3,
            'attributes' => [],
            'conditions' => [],
        ],
    ];
    $storage->putItems('1', 'default', $userExistingItems, CartRevision::none());

    config(['cart.migration.merge_strategy' => 'add_quantities']);

    $guestSessionId = session()->getId();
    $this->cartMigration->migrateGuestCartToUser(1, 'default', $guestSessionId);

    $userItems = $storage->getItems('1', 'default');
    expect($userItems)->toHaveCount(1);
    expect($userItems['product-1']['quantity'])->toBe(5);
});

it('can handle merge conflicts with keep highest quantity strategy', function (): void {
    session(['id' => 'guest_session_789']);
    Cart::add('product-1', 'Test Product', 10.00, 5);

    $storage = Cart::storage();
    $userExistingItems = [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Test Product',
            'price' => 1000,
            'quantity' => 3,
            'attributes' => [],
            'conditions' => [],
        ],
    ];
    $storage->putItems('1', 'default', $userExistingItems, CartRevision::none());

    config(['cart.migration.merge_strategy' => 'keep_highest_quantity']);

    $guestSessionId = session()->getId();
    $this->cartMigration->migrateGuestCartToUser(1, 'default', $guestSessionId);

    $userItems = $storage->getItems('1', 'default');
    expect($userItems)->toHaveCount(1);
    expect($userItems['product-1']['quantity'])->toBe(5);
});

it('can handle merge conflicts with keep user cart strategy', function (): void {
    session(['id' => 'guest_session_abc']);
    Cart::add('product-1', 'Test Product', 10.00, 5);

    $storage = Cart::storage();
    $userExistingItems = [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Test Product',
            'price' => 1000,
            'quantity' => 3,
            'attributes' => [],
            'conditions' => [],
        ],
    ];
    $storage->putItems('1', 'default', $userExistingItems, CartRevision::none());

    config(['cart.migration.merge_strategy' => 'keep_user_cart']);

    $guestSessionId = session()->getId();
    $this->cartMigration->migrateGuestCartToUser(1, 'default', $guestSessionId);

    $userItems = $storage->getItems('1', 'default');
    expect($userItems)->toHaveCount(1);
    expect($userItems['product-1']['quantity'])->toBe(3);
});

it('can handle merge conflicts with replace with guest strategy', function (): void {
    session(['id' => 'guest_session_def']);
    Cart::add('product-1', 'Test Product', 10.00, 5);

    $storage = Cart::storage();
    $userExistingItems = [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Test Product',
            'price' => 1000,
            'quantity' => 3,
            'attributes' => [],
            'conditions' => [],
        ],
    ];
    $storage->putItems('1', 'default', $userExistingItems, CartRevision::none());

    config(['cart.migration.merge_strategy' => 'replace_with_guest']);

    $guestSessionId = session()->getId();
    $this->cartMigration->migrateGuestCartToUser(1, 'default', $guestSessionId);

    $userItems = $storage->getItems('1', 'default');
    expect($userItems)->toHaveCount(1);
    expect($userItems['product-1']['quantity'])->toBe(5);
});

it('dispatches cart merged event on successful migration', function (): void {
    Event::fake();

    session(['id' => 'guest_session_event']);
    Cart::add('product-1', 'Test Product', 10.00, 2);

    $guestSessionId = session()->getId();
    $this->cartMigration->migrateGuestCartToUser(1, 'default', $guestSessionId);

    Event::assertDispatched(CartMerged::class, function ($event) {
        return $event->targetCart->instance() === 'default' &&
               $event->sourceCart->instance() === 'default' &&
               $event->totalItemsMerged === 2;
    });
});

it('handles user login event automatically when configured', function (): void {
    $connection = app('db')->connection();
    $storage = new DatabaseStorage($connection);
    $cart = new AIArmada\Cart\Cart($storage, 'migration_test');

    config(['cart.migration.auto_migrate_on_login' => true]);

    Auth::shouldReceive('id')->andReturn(1);
    Auth::shouldReceive('user')->andReturn($this->user);
    Auth::shouldReceive('check')->andReturn(true);

    Session::shouldReceive('getId')->andReturn('guest_session_login_123');
    Session::shouldReceive('flash')->withAnyArgs()->andReturn(true);
    Session::shouldReceive('put')->withAnyArgs()->andReturn(true);
    Session::shouldReceive('pull')->with(HandleUserLoginAttempt::PRE_LOGIN_SESSION_KEY)->andReturn('guest_session_login_123');

    $storage->putItems('guest_session_login_123', 'default', [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Test Product',
            'price' => 1000,
            'quantity' => 2,
            'attributes' => [],
        ],
    ], CartRevision::none());

    $listener = new HandleUserLogin(
        app(MigrateCartOnLoginAction::class),
        app(Container::class),
    );
    $event = new Login('web', $this->user, false);

    $guestItems = $storage->getItems('guest_session_login_123', 'default');
    expect(array_sum(array_column($guestItems, 'quantity')))->toBe(2);

    $userItems = $storage->getItems('1', 'default');
    expect(array_sum(array_column($userItems, 'quantity')))->toBe(0);

    $listener->handle($event);

    $userItemsAfter = $storage->getItems('1', 'default');
    expect(array_sum(array_column($userItemsAfter, 'quantity')))->toBe(2);

    $guestItemsAfter = $storage->getItems('guest_session_login_123', 'default');
    expect(array_sum(array_column($guestItemsAfter, 'quantity')))->toBe(0);
});

it('migrates guest carts into the authenticated owner cart when owner scoping is enabled', function (): void {
    config(['cart.owner.enabled' => true]);
    config(['cart.events' => false]);
    config(['cart.migration.auto_migrate_on_login' => true]);

    $connection = app('db')->connection();
    $storage = new DatabaseStorage($connection);

    $owner = User::query()->create([
        'name' => 'Owner User',
        'email' => 'owner-user@example.com',
        'password' => 'secret',
    ]);

    app()->bind(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private User $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $guestSessionId = 'guest_session_owner_login';

    $storage->putItems($guestSessionId, 'default', [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Owner Scoped Product',
            'price' => 1000,
            'quantity' => 2,
            'attributes' => [],
        ],
    ], CartRevision::none());

    Session::shouldReceive('pull')->with(HandleUserLoginAttempt::PRE_LOGIN_SESSION_KEY)->andReturn($guestSessionId);
    Session::shouldReceive('flash')->withAnyArgs()->andReturnTrue();

    $listener = new HandleUserLogin(
        app(MigrateCartOnLoginAction::class),
        app(Container::class),
    );
    $event = new Login('web', $owner, false);

    OwnerContext::withOwner($owner, fn () => $listener->handle($event));

    $guestItemsAfter = $storage->getItems($guestSessionId, 'default');
    expect(array_sum(array_column($guestItemsAfter, 'quantity')))->toBe(0);

    $ownerStorage = $storage->withOwner($owner);
    $ownerItemsAfter = $ownerStorage->getItems((string) $owner->getKey(), 'default');

    expect(array_sum(array_column($ownerItemsAfter, 'quantity')))->toBe(2);
    expect($ownerItemsAfter['product-1']['name'])->toBe('Owner Scoped Product');
});

it('binds the merged event source cart to the global guest storage while the target stays scoped', function (): void {
    config(['cart.owner.enabled' => true]);
    config(['cart.events' => true]);

    $connection = app('db')->connection();
    $storage = new DatabaseStorage($connection);

    $owner = User::query()->create([
        'name' => 'Event Owner',
        'email' => 'event-owner@example.com',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $guestIdentifier = 'event-guest-session';
    $userIdentifier = 'event-user';
    $captured = null;

    Event::listen(CartMerged::class, function (CartMerged $event) use (&$captured): void {
        $captured = $event;
    });

    $storage->putItems($guestIdentifier, 'default', [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Guest Product',
            'price' => 1000,
            'quantity' => 2,
            'attributes' => [],
        ],
    ], CartRevision::none());

    $action = new MigrateGuestCartToUserAction(
        app(CartMergeStrategyRegistry::class),
        app(CartFactory::class),
        $storage->withOwner($owner),
    );

    expect(OwnerContext::withOwner($owner, fn (): bool => $action->execute($userIdentifier, 'default', $guestIdentifier)))->toBeTrue();

    expect($captured)->toBeInstanceOf(CartMerged::class)
        ->and($captured->sourceCart->storage()->getOwnerType())->toBeNull()
        ->and($captured->sourceCart->getIdentifier())->toBe($guestIdentifier)
        ->and($captured->targetCart->storage()->getOwnerType())->toBe($owner->getMorphClass())
        ->and((string) $captured->targetCart->storage()->getOwnerId())->toBe((string) $owner->getKey());
});

it('migrates guest cart metadata into an existing user cart', function (): void {
    $storage = Cart::storage();
    $guestSessionId = 'guest_session_metadata_merge';

    $storage->putItems($guestSessionId, 'default', [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Guest Product',
            'price' => 1000,
            'quantity' => 1,
            'attributes' => [],
            'conditions' => [],
        ],
    ], CartRevision::none());
    $storage->putMetadataBatch($guestSessionId, 'default', [
        'email' => 'guest@example.com',
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    $storage->putItems('1', 'default', [
        'product-2' => [
            'id' => 'product-2',
            'name' => 'User Product',
            'price' => 1500,
            'quantity' => 1,
            'attributes' => [],
            'conditions' => [],
        ],
    ], CartRevision::none());
    $storage->putMetadataBatch('1', 'default', [
        'customer_note' => 'Keep me',
    ]);

    $this->cartMigration->migrateGuestCartToUser(1, 'default', $guestSessionId);

    $userMetadata = $storage->getAllMetadata('1', 'default');

    expect($userMetadata['email'])->toBe('guest@example.com');
    expect($userMetadata['timezone'])->toBe('Asia/Kuala_Lumpur');
    expect($userMetadata['customer_note'])->toBe('Keep me');
});

it('uses the resolved owner boundary when migrating carts in owner mode', function (): void {
    config(['cart.owner.enabled' => true]);
    config(['cart.events' => false]);

    $connection = app('db')->connection();
    $storage = new DatabaseStorage($connection);

    $owner = User::query()->create([
        'name' => 'Store Owner',
        'email' => 'store-owner@example.com',
        'password' => 'secret',
    ]);

    $user = User::query()->create([
        'name' => 'Customer User',
        'email' => 'customer-user@example.com',
        'password' => 'secret',
    ]);

    app()->bind(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private User $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $guestSessionId = 'guest_session_distinct_owner';

    $storage->putItems($guestSessionId, 'default', [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Owner Scoped Product',
            'price' => 1000,
            'quantity' => 2,
            'attributes' => [],
        ],
    ], CartRevision::none());

    $result = OwnerContext::withOwner($owner, fn () => $this->cartMigration->migrateGuestCartToUser((string) $user->getKey(), 'default', $guestSessionId));

    expect($result)->toBeTrue();

    $ownerStorage = $storage->withOwner($owner);
    $ownerItemsAfter = $ownerStorage->getItems((string) $user->getKey(), 'default');

    expect(array_sum(array_column($ownerItemsAfter, 'quantity')))->toBe(2);
    expect($ownerItemsAfter['product-1']['name'])->toBe('Owner Scoped Product');
});

it('does not mark a same-identity cart belonging to another owner as merged', function (): void {
    config(['cart.owner.enabled' => true]);
    config(['cart.events' => false]);

    $connection = app('db')->connection();
    $storage = new DatabaseStorage($connection);
    $ownerA = User::query()->create([
        'name' => 'Merge Owner A',
        'email' => 'merge-owner-a@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::query()->create([
        'name' => 'Merge Owner B',
        'email' => 'merge-owner-b@example.com',
        'password' => 'secret',
    ]);

    $userIdentifier = 'shared-user';
    $guestIdentifier = 'shared-guest';

    $storage->withOwner($ownerB)->putItems($userIdentifier, 'default', [
        'foreign-product' => ['id' => 'foreign-product', 'quantity' => 7],
    ], CartRevision::none());
    $storage->putItems($guestIdentifier, 'default', [
        'guest-product' => ['id' => 'guest-product', 'quantity' => 2],
    ], CartRevision::none());

    $result = OwnerContext::withOwner($ownerA, fn (): bool => $this->cartMigration->migrateGuestCartToUser(
        $userIdentifier,
        'default',
        $guestIdentifier,
    ));

    expect($result)->toBeTrue()
        ->and($storage->withOwner($ownerA)->getItems($userIdentifier, 'default'))->toHaveKey('guest-product')
        ->and($storage->withOwner($ownerB)->getItems($userIdentifier, 'default')['foreign-product']['quantity'])->toBe(7)
        ->and(DB::table('carts')
            ->where('identifier', $userIdentifier)
            ->where('instance', 'default')
            ->where('owner_id', $ownerB->getKey())
            ->value('merged_into_id'))->toBeNull();
});

it('returns false when guest cart is empty', function (): void {
    session(['id' => 'empty_guest_session']);
    expect(Cart::count())->toBe(0);

    $guestSessionId = session()->getId();
    $result = $this->cartMigration->migrateGuestCartToUser(1, 'default', $guestSessionId);

    expect($result)->toBeFalse();
});

it('validates merge strategy configuration', function (): void {
    config(['cart.migration.merge_strategy' => 'invalid_strategy']);

    session(['id' => 'guest_session_validation']);
    Cart::add('product-1', 'Test Product', 10.00, 2);

    $storage = Cart::storage();
    $userExistingItems = [
        'product-1' => [
            'id' => 'product-1',
            'name' => 'Test Product',
            'price' => 1000,
            'quantity' => 3,
            'attributes' => [],
            'conditions' => [],
        ],
    ];
    $storage->putItems('1', 'default', $userExistingItems, CartRevision::none());

    $guestSessionId = session()->getId();
    $this->cartMigration->migrateGuestCartToUser(1, 'default', $guestSessionId);

    $userItems = $storage->getItems('1', 'default');
    expect($userItems['product-1']['quantity'])->toBe(5);
});

it('preserves cart item attributes during migration', function (): void {
    session(['id' => 'guest_session_attributes']);
    Cart::add('product-1', 'Test Product', 10.00, 1, [
        'color' => 'red',
        'size' => 'large',
        'gift_wrap' => true,
    ]);

    $guestSessionId = session()->getId();
    $this->cartMigration->migrateGuestCartToUser(1, 'default', $guestSessionId);

    $storage = Cart::storage();
    $userItems = $storage->getItems('1', 'default');
    $firstItem = array_values($userItems)[0];

    expect($firstItem['attributes']['color'])->toBe('red');
    expect($firstItem['attributes']['size'])->toBe('large');
    expect($firstItem['attributes']['gift_wrap'])->toBe(true);
});
