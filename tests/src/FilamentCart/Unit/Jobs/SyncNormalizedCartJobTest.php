<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Features\Snapshots\Actions\NormalizedCartSynchronizer;
use AIArmada\Cart\Features\Snapshots\EntryPoints\Jobs\SyncNormalizedCartJob;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot;
use AIArmada\Cart\Features\Snapshots\Services\CartSyncManager;
use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\Cart\Storage\CartStorageSnapshot;
use AIArmada\Cart\Storage\StorageInterface;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;

function syncJobSnapshot(): CartStorageSnapshot
{
    return new CartStorageSnapshot('cart-id', 1, [
        'item-1' => [
            'id' => 'item-1',
            'name' => 'Product A',
            'quantity' => 1,
            'price' => 1500,
            'attributes' => [],
            'conditions' => [],
        ],
    ], [], [], null, null);
}

function syncJobCart(MockInterface $storage, string $identifier): Cart
{
    $storage->shouldReceive('getVersion')->andReturn(1);
    $storage->shouldReceive('getId')->andReturn(null);
    $storage->shouldReceive('getCreatedAt')->andReturn(null);
    $storage->shouldReceive('getUpdatedAt')->andReturn(null);
    $storage->shouldReceive('getSnapshot')->andReturn(syncJobSnapshot());

    return new Cart($storage, $identifier);
}

describe('SyncNormalizedCartJob', function (): void {
    it('can be constructed with identifier and instance', function (): void {
        $job = new SyncNormalizedCartJob(
            identifier: 'user-123',
            instance: 'default',
        );

        expect($job->identifier)->toBe('user-123');
        expect($job->instance)->toBe('default');
    });

    it('uses queue name from config', function (): void {
        config(['cart.snapshots.synchronization.queue_name' => 'custom-queue']);
        config(['cart.snapshots.synchronization.queue_connection' => 'redis']);

        $job = new SyncNormalizedCartJob(
            identifier: 'user-456',
            instance: 'checkout',
        );

        expect($job->queue)->toBe('custom-queue');
        expect($job->connection)->toBe('redis');
    });

    it('defaults queue when config is not set', function (): void {
        $sync = config('cart.snapshots.synchronization', []);
        unset($sync['queue_name'], $sync['queue_connection']);
        config(['cart.snapshots.synchronization' => $sync]);

        $job = new SyncNormalizedCartJob(
            identifier: 'user-789',
            instance: 'default',
        );

        expect($job->queue)->toBe('cart-sync');
        expect($job->connection)->toBe(config('queue.default', 'sync'));
    });

    it('syncs a resolved cart on handle', function (): void {
        config(['cart.owner.enabled' => false]);

        $cart = syncJobCart(Mockery::mock(StorageInterface::class), 'user-123');

        $cartInstances = Mockery::mock(CartInstanceManager::class);
        $cartInstances
            ->shouldReceive('resolve')
            ->once()
            ->with('default', 'user-123')
            ->andReturn($cart);
        $cartInstances
            ->shouldReceive('prepare')
            ->once()
            ->with($cart)
            ->andReturn($cart);

        $this->app->instance(CartInstanceManager::class, $cartInstances);

        $syncManager = new CartSyncManager(new NormalizedCartSynchronizer, $cartInstances);
        $this->app->instance(CartSyncManager::class, $syncManager);

        $job = new SyncNormalizedCartJob(
            identifier: 'user-123',
            instance: 'default',
        );

        $job->handle();

        expect(CartSnapshot::query()->where('identifier', 'user-123')->where('instance', 'default')->exists())->toBeTrue();
    });

    it('logs and rethrows when sync fails', function (): void {
        config(['cart.owner.enabled' => false]);

        $cart = syncJobCart(Mockery::mock(StorageInterface::class), 'user-999');

        $cartInstances = Mockery::mock(CartInstanceManager::class);
        $cartInstances
            ->shouldReceive('resolve')
            ->once()
            ->with('default', 'user-999')
            ->andReturn($cart);
        $cartInstances
            ->shouldReceive('prepare')
            ->once()
            ->with($cart)
            ->andReturn($cart);

        $this->app->instance(CartInstanceManager::class, $cartInstances);

        $syncManager = new CartSyncManager(new NormalizedCartSynchronizer, $cartInstances);
        $this->app->instance(CartSyncManager::class, $syncManager);

        Event::listen('eloquent.saving: ' . CartSnapshot::class, static function (): void {
            throw new RuntimeException('boom');
        });

        Log::shouldReceive('error')
            ->once()
            ->with('Failed to synchronize normalized cart snapshot', Mockery::on(function (array $context): bool {
                return $context['identifier'] === 'user-999'
                    && $context['instance'] === 'default'
                    && $context['message'] === 'boom';
            }));

        $job = new SyncNormalizedCartJob(
            identifier: 'user-999',
            instance: 'default',
        );

        $job->handle();
    })->throws(RuntimeException::class);
});
