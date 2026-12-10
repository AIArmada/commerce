<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Features\Snapshots\Actions\NormalizedCartSynchronizer;
use AIArmada\Cart\Features\Snapshots\EntryPoints\Jobs\SyncNormalizedCartJob;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot;
use AIArmada\Cart\Features\Snapshots\Services\CartSyncManager;
use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\Cart\Runtime\CartOwnerIdentity;
use AIArmada\Cart\Storage\CartStorageSnapshot;
use AIArmada\Cart\Storage\StorageInterface;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

function cartSyncManagerSnapshot(array $items = []): CartStorageSnapshot
{
    return new CartStorageSnapshot('cart-id', 1, $items, [], [], null, null);
}

function cartSyncManagerCart(MockInterface $storage, string $identifier = 'user-123'): Cart
{
    $storage->shouldReceive('getVersion')->andReturn(1);
    $storage->shouldReceive('getId')->andReturn(null);
    $storage->shouldReceive('getCreatedAt')->andReturn(null);
    $storage->shouldReceive('getUpdatedAt')->andReturn(null);
    $storage->shouldReceive('getSnapshot')->andReturn(cartSyncManagerSnapshot([
        'item-1' => [
            'id' => 'item-1',
            'name' => 'Product A',
            'quantity' => 1,
            'price' => 1500,
            'attributes' => [],
            'conditions' => [],
        ],
    ]));

    return new Cart(
        storage: $storage,
        identifier: $identifier,
        events: null,
        instanceName: 'default',
        eventsEnabled: false,
    );
}

describe('CartSyncManager', function (): void {
    beforeEach(function (): void {
        config(['cart.owner.enabled' => false]);

        $this->synchronizer = new NormalizedCartSynchronizer;
        $this->cartInstances = Mockery::mock(CartInstanceManager::class);
        $this->manager = new CartSyncManager($this->synchronizer, $this->cartInstances);
        Queue::fake();
    });

    it('syncs cart synchronously by default', function (): void {
        Config::set('cart.snapshots.synchronization.queue_sync', false);

        $cart = cartSyncManagerCart(Mockery::mock(StorageInterface::class));
        $this->cartInstances->shouldReceive('prepare')->with($cart)->andReturn($cart);

        $this->manager->sync($cart);

        Queue::assertNothingPushed();
        expect(CartSnapshot::query()->where('identifier', 'user-123')->where('instance', 'default')->exists())->toBeTrue();
    });

    it('queues sync if configured', function (): void {
        Config::set('cart.snapshots.synchronization.queue_sync', true);

        $storage = Mockery::mock(StorageInterface::class);
        $storage->shouldReceive('getOwnerType')->andReturn(null);
        $storage->shouldReceive('getOwnerId')->andReturn(null);

        $cart = new Cart(
            storage: $storage,
            identifier: 'user-123',
            events: null,
            instanceName: 'default',
            eventsEnabled: false,
        );

        $this->cartInstances->shouldReceive('prepare')->with($cart)->andReturn($cart);

        $this->manager->sync($cart);

        Queue::assertPushed(SyncNormalizedCartJob::class, function ($job) {
            return $job->identifier === 'user-123'
                && $job->instance === 'default'
                && $job->ownerType === null
                && $job->ownerId === null
                && $job->ownerIsGlobal === true;
        });

        expect(CartSnapshot::query()->where('identifier', 'user-123')->exists())->toBeFalse();
    });

    it('forces synchronous sync even if queued configured', function (): void {
        Config::set('cart.snapshots.synchronization.queue_sync', true);

        $cart = cartSyncManagerCart(Mockery::mock(StorageInterface::class));
        $this->cartInstances->shouldReceive('prepare')->with($cart)->andReturn($cart);

        $this->manager->sync($cart, force: true);

        Queue::assertNothingPushed();
        expect(CartSnapshot::query()->where('identifier', 'user-123')->where('instance', 'default')->exists())->toBeTrue();
    });

    it('syncs by identity', function (): void {
        $cart = cartSyncManagerCart(Mockery::mock(StorageInterface::class));
        $this->cartInstances->shouldReceive('resolve')->with('default', 'user-123')->andReturn($cart);
        $this->cartInstances->shouldReceive('prepare')->with($cart)->andReturn($cart);

        $this->manager->syncByIdentity('default', 'user-123');

        expect(CartSnapshot::query()->where('identifier', 'user-123')->where('instance', 'default')->exists())->toBeTrue();
    });

    it('deletes by identity', function (): void {
        $cart = cartSyncManagerCart(Mockery::mock(StorageInterface::class));
        $this->cartInstances->shouldReceive('prepare')->with($cart)->andReturn($cart);
        $this->manager->sync($cart, force: true);

        expect(CartSnapshot::query()->where('identifier', 'user-123')->exists())->toBeTrue();

        $this->manager->deleteByIdentity('default', 'user-123');

        expect(CartSnapshot::query()->where('identifier', 'user-123')->exists())->toBeFalse();
    });

    it('deletes by identity with explicit owner tuple', function (): void {
        Config::set('cart.owner.enabled', true);

        $user = User::query()->create([
            'name' => 'Sync Owner',
            'email' => 'sync-owner@example.com',
            'password' => 'secret',
        ]);

        OwnerContext::withOwner($user, function () use ($user): void {
            $snapshot = CartSnapshot::query()->create([
                'identifier' => 'user-123',
                'instance' => 'default',
            ]);
            $snapshot->assignOwner($user);
            $snapshot->save();
        });

        $identity = CartOwnerIdentity::fromTypeAndId($user->getMorphClass(), (string) $user->getKey());

        OwnerContext::withOwner($user, fn () => $this->manager->deleteByIdentity('default', 'user-123', $identity));

        $exists = OwnerContext::withOwner($user, static fn (): bool => CartSnapshot::query()->where('identifier', 'user-123')->exists());
        expect($exists)->toBeFalse();
    });
});
