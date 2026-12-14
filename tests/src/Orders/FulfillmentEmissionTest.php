<?php

declare(strict_types=1);

use AIArmada\Orders\EntryPoints\Listeners\AttributeCommissionOnFulfillment;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Features\Payments\Actions\PaymentConfirmed;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\OrdersServiceProvider;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;
use Illuminate\Support\Facades\Event;

it('schedules fulfillment dispatch when payment confirms', function (): void {
    $order = new Order;
    $order->forceFill([
        'order_number' => 'ORD-FULFILL-001',
        'status' => PendingPayment::class,
        'currency' => 'USD',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);
    $order->save();

    Event::fake([OrderFulfillmentRequired::class]);

    $invokeCommitHooks = captureAfterCommitHooks();

    $result = (new PaymentConfirmed($order, 'txn-fulfill-1', 'stripe', 10000))->handle();

    expect($result->status)->toBeInstanceOf(Processing::class);

    $invokeCommitHooks();

    Event::assertDispatched(
        OrderFulfillmentRequired::class,
        fn (OrderFulfillmentRequired $event): bool => $event->order->is($order)
            && $event->transactionId === 'txn-fulfill-1'
            && $event->gateway === 'stripe'
    );
});

it('does not schedule fulfillment for duplicate payment delivery', function (): void {
    $order = new Order;
    $order->forceFill([
        'order_number' => 'ORD-FULFILL-002',
        'status' => PendingPayment::class,
        'currency' => 'USD',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);
    $order->save();

    (new PaymentConfirmed($order, 'txn-fulfill-2', 'stripe', 10000))->handle();

    Event::fake([OrderFulfillmentRequired::class]);

    $invokeCommitHooks = captureAfterCommitHooks();

    (new PaymentConfirmed($order->fresh(), 'txn-fulfill-2', 'stripe', 10000))->handle();

    $invokeCommitHooks();

    Event::assertNotDispatched(OrderFulfillmentRequired::class);
});

it('attributes commission on fulfillment when the integration is enabled', function (): void {
    config()->set('orders.integrations.affiliates.enabled', true);

    $order = new Order;
    $order->forceFill([
        'order_number' => 'ORD-FULFILL-003',
        'status' => Processing::class,
        'paid_at' => now(),
        'currency' => 'USD',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);
    $order->save();

    Event::fake([CommissionAttributionRequired::class]);

    app(AttributeCommissionOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-fulfill-3', 'stripe')
    );

    Event::assertDispatched(
        CommissionAttributionRequired::class,
        fn (CommissionAttributionRequired $event): bool => $event->order->is($order)
    );
});

it('skips attribution on fulfillment when the integration is disabled', function (): void {
    config()->set('orders.integrations.affiliates.enabled', false);

    $order = new Order;
    $order->forceFill([
        'order_number' => 'ORD-FULFILL-004',
        'status' => Processing::class,
        'currency' => 'USD',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);
    $order->save();

    Event::fake([CommissionAttributionRequired::class]);

    app(AttributeCommissionOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-fulfill-4', 'stripe')
    );

    Event::assertNotDispatched(CommissionAttributionRequired::class);
});

it('registers commission attribution on the fulfillment event', function (): void {
    app()->register(OrdersServiceProvider::class);

    expect(Event::getRawListeners()[OrderFulfillmentRequired::class] ?? [])
        ->toContain(AttributeCommissionOnFulfillment::class);
});

it('dispatches commission attribution only once on fulfillment replay', function (): void {
    config()->set('orders.integrations.affiliates.enabled', true);
    $order = Order::factory()->paid()->create();
    Event::fake([CommissionAttributionRequired::class]);

    $listener = app(AttributeCommissionOnFulfillment::class);
    $event = new OrderFulfillmentRequired($order, 'txn-commission-replay', 'stripe');
    $listener->handle($event);
    $completedAt = $order->fresh()->commission_attributed_at;

    $listener->handle($event);

    Event::assertDispatchedTimes(CommissionAttributionRequired::class, 1);
    expect($completedAt)->not->toBeNull()
        ->and($order->fresh()->commission_attributed_at->equalTo($completedAt))->toBeTrue();
});

it('does not complete commission attribution when its listener throws', function (): void {
    config()->set('orders.integrations.affiliates.enabled', true);
    $order = Order::factory()->paid()->create(['metadata' => ['original' => true]]);
    Event::forget(CommissionAttributionRequired::class);
    Event::listen(CommissionAttributionRequired::class, function (CommissionAttributionRequired $event): void {
        $event->order->forceFill(['metadata' => ['partial' => true]])->save();

        throw new RuntimeException('Attribution failed.');
    });

    $listener = app(AttributeCommissionOnFulfillment::class);
    $event = new OrderFulfillmentRequired($order, 'txn-commission-retry', 'stripe');

    expect(fn () => $listener->handle($event))->toThrow(RuntimeException::class, 'Attribution failed.')
        ->and($order->fresh()->commission_attributed_at)->toBeNull()
        ->and($order->fresh()->metadata)->toBe(['original' => true]);

    Event::fake([CommissionAttributionRequired::class]);
    $listener->handle($event);

    Event::assertDispatchedTimes(CommissionAttributionRequired::class, 1);
    expect($order->fresh()->commission_attributed_at)->not->toBeNull();
});
