<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentOrders\Fixtures\TestOwner;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentOrders\Resources\OrderResource;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Created;

uses(FilamentTestCase::class);

beforeEach(function (): void {
    $this->resetUuidTestOwners();

    config()->set('orders.owner.enabled', true);
    config()->set('orders.owner.include_global', true);
    config()->set('orders.owner.auto_assign_on_create', true);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));
});

it('scopes OrderResource to current owner plus global', function (): void {
    config()->set('orders.owner.auto_assign_on_create', false);

    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

    $orderA = OwnerContext::withOwner($ownerA, function () use ($ownerA): Order {
        $order = Order::query()->make([
            'status' => Created::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        $order->assignOwner($ownerA);
        $order->save();

        return $order;
    });

    $orderB = OwnerContext::withOwner($ownerB, function () use ($ownerB): Order {
        $order = Order::query()->make([
            'status' => Created::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        $order->assignOwner($ownerB);
        $order->save();

        return $order;
    });

    $orderGlobal = OwnerContext::withOwner(null, function (): Order {
        return Order::query()->create([
            'owner_type' => null,
            'owner_id' => null,
            'status' => Created::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);
    });

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $ids = OrderResource::getEloquentQuery()->pluck('id')->all();

    expect($ids)
        ->toContain($orderA->id)
        ->toContain($orderGlobal->id)
        ->not->toContain($orderB->id);
});
