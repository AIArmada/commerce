<?php

declare(strict_types=1);

use AIArmada\Cart\Events\CartAbandoned;
use AIArmada\Cart\Events\CartCheckoutStarted;
use AIArmada\Cart\Features\Snapshots\Actions\ReconcileMergedCartSnapshot;
use AIArmada\Cart\Features\Snapshots\Actions\StartCartCheckout;
use AIArmada\Cart\Features\Snapshots\Api\CartAbandonmentMarker;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshotItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

it('rechecks activity before marking a snapshot abandoned and emits only one event', function (): void {
    config(['cart.owner.enabled' => false]);
    Event::fake([CartAbandoned::class]);
    $snapshot = CartSnapshot::factory()->create([
        'items_count' => 1,
        'quantity' => 1,
        'checkout_started_at' => now()->subHour(),
        'checkout_abandoned_at' => null,
        'last_activity_at' => now(),
    ]);

    $marker = app(CartAbandonmentMarker::class);
    $cutoff = CarbonImmutable::now()->subMinutes(30);

    expect($marker->execute((string) $snapshot->getKey(), $cutoff))->toBeFalse();
    Event::assertNotDispatched(CartAbandoned::class);

    $snapshot->update(['last_activity_at' => now()->subHour()]);

    expect($marker->execute((string) $snapshot->getKey(), $cutoff))->toBeTrue();
    expect($marker->execute((string) $snapshot->getKey(), $cutoff))->toBeFalse();
    Event::assertDispatchedTimes(CartAbandoned::class, 1);
});

it('starts checkout only once even when called with a stale snapshot model', function (): void {
    config(['cart.owner.enabled' => false]);
    Event::fake([CartCheckoutStarted::class]);

    $snapshot = CartSnapshot::factory()->create(['checkout_started_at' => null]);
    $action = app(StartCartCheckout::class);
    $action->execute($snapshot);
    $action->execute($snapshot);

    expect($snapshot->fresh()->checkout_started_at)->not->toBeNull();
    Event::assertDispatchedTimes(CartCheckoutStarted::class, 1);
});

it('does not emit lifecycle events when snapshot persistence is cancelled', function (): void {
    config(['cart.owner.enabled' => false]);
    $dispatcher = CartSnapshot::getEventDispatcher();
    Event::fake([CartCheckoutStarted::class, CartAbandoned::class]);

    $pending = CartSnapshot::factory()->create(['checkout_started_at' => null]);
    $stale = CartSnapshot::factory()->create([
        'items_count' => 1,
        'quantity' => 1,
        'checkout_started_at' => now()->subHour(),
        'checkout_abandoned_at' => null,
        'last_activity_at' => now()->subHour(),
    ]);

    $fakeDispatcher = CartSnapshot::getEventDispatcher();
    CartSnapshot::setEventDispatcher(clone $dispatcher);
    CartSnapshot::saving(static fn (): bool => false);

    try {
        expect(fn () => app(StartCartCheckout::class)->execute($pending))
            ->toThrow(RuntimeException::class, 'Unable to persist cart checkout start.')
            ->and(fn () => app(CartAbandonmentMarker::class)->execute((string) $stale->getKey(), CarbonImmutable::now()->subMinutes(30)))
            ->toThrow(RuntimeException::class, 'Unable to persist cart abandonment.');

        expect($pending->fresh()->checkout_started_at)->toBeNull()
            ->and($stale->fresh()->checkout_abandoned_at)->toBeNull();

        Event::assertNotDispatched(CartCheckoutStarted::class);
        Event::assertNotDispatched(CartAbandoned::class);
    } finally {
        CartSnapshot::setEventDispatcher($fakeDispatcher);
    }
});

it('rolls back snapshot item transfers when a later transfer is vetoed', function (): void {
    config(['cart.owner.enabled' => false]);
    $source = CartSnapshot::factory()->create();
    $target = CartSnapshot::factory()->create();
    $first = CartSnapshotItem::query()->create([
        'cart_id' => $source->id, 'item_id' => 'first', 'name' => 'First', 'price' => 100, 'quantity' => 1,
    ]);
    $second = CartSnapshotItem::query()->create([
        'cart_id' => $source->id, 'item_id' => 'second', 'name' => 'Second', 'price' => 100, 'quantity' => 1,
    ]);
    CartSnapshotItem::saving(static fn (CartSnapshotItem $item): bool => ! $item->is($second));

    $action = app(ReconcileMergedCartSnapshot::class);
    $method = new ReflectionMethod($action, 'transferChildren');

    expect(fn () => $source->getConnection()->transaction(fn () => $method->invoke($action, $source, $target)))
        ->toThrow(RuntimeException::class, 'Cart item transfer was cancelled.')
        ->and($first->fresh()->cart_id)->toBe($source->id)
        ->and($second->fresh()->cart_id)->toBe($source->id);
});

it('does not publish checkout or abandonment transitions rolled back by an outer transaction', function (): void {
    config(['cart.owner.enabled' => false]);
    Event::fake([CartCheckoutStarted::class, CartAbandoned::class]);

    $pending = CartSnapshot::factory()->create(['checkout_started_at' => null]);
    $stale = CartSnapshot::factory()->create([
        'items_count' => 1,
        'quantity' => 1,
        'checkout_started_at' => now()->subHour(),
        'checkout_abandoned_at' => null,
        'last_activity_at' => now()->subHour(),
    ]);
    $cutoff = CarbonImmutable::now()->subMinutes(30);

    expect(fn () => DB::transaction(function () use ($pending, $stale, $cutoff): void {
        app(StartCartCheckout::class)->execute($pending);
        expect(app(CartAbandonmentMarker::class)->execute((string) $stale->getKey(), $cutoff))->toBeTrue();
        Event::assertNotDispatched(CartCheckoutStarted::class);
        Event::assertNotDispatched(CartAbandoned::class);

        throw new RuntimeException('rollback lifecycle transitions');
    }))->toThrow(RuntimeException::class, 'rollback lifecycle transitions');

    expect($pending->fresh()->checkout_started_at)->toBeNull()
        ->and($stale->fresh()->checkout_abandoned_at)->toBeNull();
    Event::assertNotDispatched(CartCheckoutStarted::class);
    Event::assertNotDispatched(CartAbandoned::class);

    app(StartCartCheckout::class)->execute($pending);
    expect(app(CartAbandonmentMarker::class)->execute((string) $stale->getKey(), $cutoff))->toBeTrue();
    Event::assertDispatchedTimes(CartCheckoutStarted::class, 1);
    Event::assertDispatchedTimes(CartAbandoned::class, 1);
});
