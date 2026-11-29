<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\TestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\FilamentOrders\Persistence\FilamentOrdersCache;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;
use AIArmada\Orders\States\Returned;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(TestCase::class);

it('forgets the global stats through owner-scoped cache tags', function (): void {
    Cache::spy();

    FilamentOrdersCache::forgetForOrder(new Order([
        'owner_type' => null,
        'owner_id' => null,
    ]));

    Cache::shouldHaveReceived('tags')->with(['owner:' . OwnerScopeKey::GLOBAL])->twice();
});

it('forgets the owner-specific stats through owner-scoped cache tags', function (): void {
    Cache::spy();

    $order = new Order;
    $order->forceFill([
        'owner_type' => 'App\\Models\\Store',
        'owner_id' => 'store-123',
    ]);

    FilamentOrdersCache::forgetForOrder($order);

    $ownerKey = OwnerScopeKey::forTypeAndId('App\\Models\\Store', 'store-123');

    Cache::shouldHaveReceived('tags')->with(['owner:' . $ownerKey])->twice();
});

it('rejects empty-string owner payloads', function (): void {
    $order = new Order;
    $order->forceFill([
        'owner_type' => '',
        'owner_id' => '',
    ]);

    FilamentOrdersCache::forgetForOrder($order);
})->throws(InvalidArgumentException::class);

it('excludes reversed and terminal non-revenue orders from revenue totals', function (): void {
    Cache::flush();

    Order::factory()->paid()->create(['grand_total' => 1000, 'currency' => 'MYR']);

    foreach ([Canceled::class, Refunded::class, Returned::class, Fraud::class] as $status) {
        Order::factory()->create([
            'status' => $status,
            'paid_at' => now(),
            'grand_total' => 5000,
            'currency' => 'MYR',
        ]);
    }

    $stats = FilamentOrdersCache::rememberStats();

    expect($stats['todayRevenue'])->toBe(1000)
        ->and($stats['monthlyRevenue'])->toBe(1000);
});

it('computes dashboard statistics with one cached aggregate query', function (): void {
    config()->set('orders.owner.enabled', false);

    // Exclude initial tenant hydration from the aggregate query budget.
    OwnerContext::resolve();

    DB::enableQueryLog();
    DB::flushQueryLog();

    $first = FilamentOrdersCache::rememberStats();
    $queriesAfterFirstRead = count(DB::getQueryLog());

    $second = FilamentOrdersCache::rememberStats();

    expect($queriesAfterFirstRead)->toBe(1)
        ->and(count(DB::getQueryLog()))->toBe($queriesAfterFirstRead)
        ->and($second)->toBe($first)
        ->and($first['statusCounts'])->toHaveCount(12);
});
