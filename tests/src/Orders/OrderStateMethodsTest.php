<?php

declare(strict_types=1);

use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Completed;
use AIArmada\Orders\States\Created;
use AIArmada\Orders\States\Delivered;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\OnHold;
use AIArmada\Orders\States\OrderStatus;
use AIArmada\Orders\States\PaymentFailed;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\Refunded;
use AIArmada\Orders\States\Returned;
use AIArmada\Orders\States\Shipped;

describe('Order State Methods - Direct Class Testing', function (): void {
    it('preserves Delivered state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => Delivered::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect(Delivered::$name)->toBe('delivered');
        expect($order->status->color())->toBe('success');
        expect($order->status->icon())->toBe('heroicon-o-check');
        expect($order->status->label())->toBeString();
        expect($order->status->canRefund())->toBeTrue();
        expect($order->status->isFinal())->toBeFalse();
        expect($order->status->canCancel())->toBeFalse();
        expect($order->status->canModify())->toBeFalse();
    });

    it('preserves Fraud state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => Fraud::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect(Fraud::$name)->toBe('fraud');
        expect($order->status->color())->toBe('danger');
        expect($order->status->icon())->toBe('heroicon-o-exclamation-triangle');
        expect($order->status->label())->toBeString();
        expect($order->status->isFinal())->toBeTrue();
        expect($order->status->canCancel())->toBeFalse();
        expect($order->status->canRefund())->toBeFalse();
        expect($order->status->canModify())->toBeFalse();
    });

    it('preserves OnHold state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => OnHold::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect(OnHold::$name)->toBe('on_hold');
        expect($order->status->color())->toBe('gray');
        expect($order->status->icon())->toBe('heroicon-o-pause-circle');
        expect($order->status->label())->toBeString();
        expect($order->status->canCancel())->toBeTrue();
        expect($order->status->isFinal())->toBeFalse();
        expect($order->status->canRefund())->toBeFalse();
        expect($order->status->canModify())->toBeFalse();
    });

    it('preserves PaymentFailed state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => PaymentFailed::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect(PaymentFailed::$name)->toBe('payment_failed');
        expect($order->status->color())->toBe('danger');
        expect($order->status->icon())->toBe('heroicon-o-x-mark');
        expect($order->status->label())->toBeString();
        expect($order->status->isFinal())->toBeTrue();
        expect($order->status->canCancel())->toBeFalse();
        expect($order->status->canRefund())->toBeFalse();
        expect($order->status->canModify())->toBeFalse();
    });

    it('preserves Processing state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => Processing::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect(Processing::$name)->toBe('processing');
        expect($order->status->color())->toBe('info');
        expect($order->status->icon())->toBe('heroicon-o-cog-6-tooth');
        expect($order->status->label())->toBeString();
        expect($order->status->canCancel())->toBeTrue();
        expect($order->status->isFinal())->toBeFalse();
        expect($order->status->canRefund())->toBeTrue();
        expect($order->status->canModify())->toBeFalse();
    });

    it('preserves Refunded state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => Refunded::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect(Refunded::$name)->toBe('refunded');
        expect($order->status->color())->toBe('gray');
        expect($order->status->icon())->toBe('heroicon-o-banknotes');
        expect($order->status->label())->toBeString();
        expect($order->status->isFinal())->toBeTrue();
        expect($order->status->canCancel())->toBeFalse();
        expect($order->status->canRefund())->toBeFalse();
        expect($order->status->canModify())->toBeFalse();
    });

    it('preserves Shipped state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => Shipped::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect(Shipped::$name)->toBe('shipped');
        expect($order->status->color())->toBe('primary');
        expect($order->status->icon())->toBe('heroicon-o-truck');
        expect($order->status->label())->toBeString();
        expect($order->status->isFinal())->toBeFalse();
        expect($order->status->canCancel())->toBeFalse();
        expect($order->status->canRefund())->toBeFalse();
        expect($order->status->canModify())->toBeFalse();
    });

    it('preserves Canceled state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => Canceled::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect($order->status->color())->toBe('gray');
        expect($order->status->icon())->toBe('heroicon-o-x-circle');
        expect($order->status->label())->toBeString();
        expect($order->status->isFinal())->toBeTrue();
    });

    it('preserves Completed state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => Completed::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect($order->status->color())->toBe('success');
        expect($order->status->icon())->toBe('heroicon-o-check-circle');
        expect($order->status->label())->toBeString();
        expect($order->status->isFinal())->toBeTrue();
        expect($order->status->canRefund())->toBeTrue();
    });

    it('preserves Created state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => Created::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect($order->status->color())->toBe('gray');
        expect($order->status->icon())->toBe('heroicon-o-plus-circle');
        expect($order->status->label())->toBeString();
        expect($order->status->canCancel())->toBeTrue();
        expect($order->status->canModify())->toBeTrue();
    });

    it('preserves PendingPayment state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => PendingPayment::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect($order->status->color())->toBe('warning');
        expect($order->status->icon())->toBe('heroicon-o-clock');
        expect($order->status->label())->toBeString();
        expect($order->status->canCancel())->toBeTrue();
        expect($order->status->canModify())->toBeTrue();
    });

    it('preserves Returned state metadata and capabilities', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-STATE-' . uniqid(),
            'status' => Returned::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
        ]);

        expect($order->status->color())->toBe('warning');
        expect($order->status->icon())->toBe('heroicon-o-arrow-uturn-left');
        expect($order->status->label())->toBeString();
        expect($order->status->canRefund())->toBeTrue();
    });

    describe('OrderStatus Base Class', function (): void {
        it('has default state as Created', function (): void {
            $config = OrderStatus::config();
            expect($config->defaultStateClass)->toBe(Created::class);
        });
    });
});
