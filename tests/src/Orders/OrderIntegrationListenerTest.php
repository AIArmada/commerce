<?php

declare(strict_types=1);

use AIArmada\Orders\EntryPoints\Listeners\AttributeCommissionOnFulfillment;
use AIArmada\Orders\EntryPoints\Listeners\DeductInventoryOnPaymentConfirmed;
use AIArmada\Orders\EntryPoints\Listeners\ReleaseInventoryOnOrderCanceled;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Events\InventoryDeductionRequired;
use AIArmada\Orders\Events\InventoryReleaseRequired;
use AIArmada\Orders\Events\OrderCancelInitiated;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Events\OrderProcessingStarted;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Processing;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Event;

it('queues inventory integration listeners only after commit', function (): void {
    expect(new DeductInventoryOnPaymentConfirmed)->toBeInstanceOf(ShouldQueueAfterCommit::class)
        ->and(new ReleaseInventoryOnOrderCanceled)->toBeInstanceOf(ShouldQueueAfterCommit::class);
});

it('suppresses stale fulfillment events after cancellation but still releases inventory', function (): void {
    config()->set('orders.owner.enabled', false);
    config()->set('orders.integrations.inventory.enabled', true);
    config()->set('orders.integrations.affiliates.enabled', true);
    Event::fake([InventoryDeductionRequired::class, InventoryReleaseRequired::class, CommissionAttributionRequired::class]);

    $order = Order::factory()->create(['status' => Processing::class]);
    $processing = new OrderProcessingStarted($order, 'txn_stale', 'chip');
    $fulfillment = new OrderFulfillmentRequired($order, 'txn_stale', 'chip');

    Order::query()->whereKey($order->getKey())->update(['status' => Canceled::class]);

    (new DeductInventoryOnPaymentConfirmed)->handle($processing);
    (new AttributeCommissionOnFulfillment)->handle($fulfillment);
    (new ReleaseInventoryOnOrderCanceled)->handle(new OrderCancelInitiated($order, 'Canceled'));

    Event::assertNotDispatched(InventoryDeductionRequired::class);
    Event::assertNotDispatched(CommissionAttributionRequired::class);
    Event::assertDispatched(InventoryReleaseRequired::class);
});
