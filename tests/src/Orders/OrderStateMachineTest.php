<?php

declare(strict_types=1);

use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Features\Lifecycle\Actions\DeliveryConfirmed;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderCanceled;
use AIArmada\Orders\Features\Lifecycle\Actions\ShipmentCreated;
use AIArmada\Orders\Features\Payments\Actions\PaymentConfirmed;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderRefund;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Completed;
use AIArmada\Orders\States\Created;
use AIArmada\Orders\States\Delivered;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\OnHold;
use AIArmada\Orders\States\PaymentFailed;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\Refunded;
use AIArmada\Orders\States\Returned;
use AIArmada\Orders\States\Shipped;

describe('Order State Machine - Full Coverage', function (): void {
    describe('Complete Order Flow', function (): void {
        it('can complete full happy path order flow', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-FLOW1-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            expect($order->status)->toBeInstanceOf(Created::class);

            $order->status->transitionTo(PendingPayment::class);
            expect($order->status)->toBeInstanceOf(PendingPayment::class);

            $transition = new PaymentConfirmed($order, 'txn_123', 'stripe', 10000);
            $order = $transition->handle();
            expect($order->status)->toBeInstanceOf(Processing::class);

            $transition = new ShipmentCreated($order, 'J&T', 'JT123456789', 'ship_123');
            $order = $transition->handle();
            expect($order->status)->toBeInstanceOf(Shipped::class);

            $transition = new DeliveryConfirmed($order);
            $order = $transition->handle();
            expect($order->status)->toBeInstanceOf(Delivered::class);

            $order->status->transitionTo(Completed::class);
            expect($order->status)->toBeInstanceOf(Completed::class);
        });

        it('can handle order cancellation flow', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-FLOW2-' . uniqid(),
                'status' => PendingPayment::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $transition = new OrderCanceled($order, 'Customer request');
            $order = $transition->handle();
            expect($order->status)->toBeInstanceOf(Canceled::class);
        });

        it('can handle processing issues', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-FLOW3-' . uniqid(),
                'status' => Processing::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $order->status->transitionTo(OnHold::class);
            expect($order->status)->toBeInstanceOf(OnHold::class);

            $order->status->transitionTo(Processing::class);
            expect($order->status)->toBeInstanceOf(Processing::class);

            $order->status->transitionTo(Fraud::class);
            expect($order->status)->toBeInstanceOf(Fraud::class);
        });

        it('can handle payment failures', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-FLOW4-' . uniqid(),
                'status' => PendingPayment::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $order->status->transitionTo(PaymentFailed::class);
            expect($order->status)->toBeInstanceOf(PaymentFailed::class);
        });

        it('can handle returns and refunds', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-FLOW5-' . uniqid(),
                'status' => Shipped::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $payment = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 10000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Completed,
                'paid_at' => now(),
            ]);

            $order->status->transitionTo(Returned::class);
            expect($order->status)->toBeInstanceOf(Returned::class);

            $order = (new RegisterOrderRefund)->execute($order, 5000, 'ref_txn_123', 'Customer return', [], $payment);
            expect($order->status)->toBeInstanceOf(Returned::class);

            $order = (new RegisterOrderRefund)->execute($order, 5000, 'ref_txn_124', 'Customer return', [], $payment);
            expect($order->status)->toBeInstanceOf(Refunded::class);
        });
    });
});
