<?php

declare(strict_types=1);

use AIArmada\Orders\Contracts\OrderRefunds;
use AIArmada\Orders\Enums\RefundStatus;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\Models\OrderRefund;
use AIArmada\Orders\States\Completed;

describe('OrderRefund Model', function (): void {
    describe('OrderRefund Creation', function (): void {
        it('can create a refund', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-REF1-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $refund = OrderRefund::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 5000,
                'currency' => 'MYR',
                'reason' => 'Customer request',
                'status' => RefundStatus::Pending,
            ]);

            expect($refund)->toBeInstanceOf(OrderRefund::class)
                ->and($refund->gateway)->toBe('stripe')
                ->and($refund->amount)->toBe(5000)
                ->and($refund->reason)->toBe('Customer request')
                ->and($refund->status)->toBe(RefundStatus::Pending);
        });

        it('belongs to an order', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-REF2-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $refund = OrderRefund::create([
                'order_id' => $order->id,
                'gateway' => 'manual',
                'amount' => 2000,
                'currency' => 'MYR',
                'reason' => 'Partial refund',
                'status' => RefundStatus::Completed,
            ]);

            expect($refund->order->id)->toBe($order->id);
        });

        it('can belong to a payment', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-REF3-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $payment = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 10000,
                'currency' => 'MYR',
            ]);

            $refund = OrderRefund::create([
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'gateway' => 'stripe',
                'amount' => 3000,
                'currency' => 'MYR',
                'reason' => 'Item return',
                'status' => RefundStatus::Completed,
            ]);

            expect($refund->payment->id)->toBe($payment->id);
        });
    });

    describe('OrderRefund Status Helpers', function (): void {
        it('can check refund status', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-REF4-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $pending = OrderRefund::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 2000,
                'currency' => 'MYR',
                'reason' => 'Test',
                'status' => RefundStatus::Pending,
            ]);

            $completed = OrderRefund::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 3000,
                'currency' => 'MYR',
                'reason' => 'Test',
                'status' => RefundStatus::Completed,
            ]);

            $failed = OrderRefund::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 1000,
                'currency' => 'MYR',
                'reason' => 'Test',
                'status' => RefundStatus::Failed,
            ]);

            expect($pending->isPending())->toBeTrue()
                ->and($pending->isCompleted())->toBeFalse()
                ->and($pending->isFailed())->toBeFalse();

            expect($completed->isPending())->toBeFalse()
                ->and($completed->isCompleted())->toBeTrue()
                ->and($completed->isFailed())->toBeFalse();

            expect($failed->isPending())->toBeFalse()
                ->and($failed->isCompleted())->toBeFalse()
                ->and($failed->isFailed())->toBeTrue();
        });
    });

    describe('OrderRefund Actions', function (): void {
        it('can mark refund as completed', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-REF5-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $refund = OrderRefund::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 5000,
                'currency' => 'MYR',
                'reason' => 'Customer request',
                'status' => RefundStatus::Pending,
            ]);

            app(OrderRefunds::class)->completePendingRefund((string) $refund->getKey(), 'ref_txn_123');
            $refund->refresh();

            expect($refund->status)->toBe(RefundStatus::Completed)
                ->and($refund->transaction_id)->toBe('ref_txn_123')
                ->and($refund->refunded_at)->not->toBeNull();
        });

        it('can mark refund as failed', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-REF6-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $refund = OrderRefund::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 5000,
                'currency' => 'MYR',
                'reason' => 'Customer request',
                'status' => RefundStatus::Pending,
            ]);

            app(OrderRefunds::class)->failPendingRefund((string) $refund->getKey(), 'Gateway error');
            $refund->refresh();

            expect($refund->status)->toBe(RefundStatus::Failed)
                ->and($refund->notes)->toBe('Gateway error');
        });

        it('keeps cached refund totals aligned when amount and status change', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-REF-SYNC-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $refund = OrderRefund::create([
                'order_id' => $order->id,
                'gateway' => 'manual',
                'amount' => 5000,
                'currency' => 'MYR',
                'reason' => 'Customer request',
                'status' => RefundStatus::Pending,
            ]);

            $order->refresh();
            expect($order->getTotalPendingRefunded())->toBe(5000);

            $refund->update(['amount' => 7000]);
            $order->refresh();
            expect($order->getTotalPendingRefunded())->toBe(7000);

            $refund->update([
                'amount' => 6000,
                'status' => RefundStatus::Completed,
            ]);
            $order->refresh();

            expect($order->getTotalPendingRefunded())->toBe(0)
                ->and($order->getTotalRefunded())->toBe(6000);

            $refund->update(['amount' => 0]);
            $order->refresh();

            expect($order->getTotalRefunded())->toBe(0);
        });
    });

    describe('OrderRefund Formatting', function (): void {
        it('can format amount in different currencies', function (): void {
            $myrOrder = Order::create([
                'order_number' => 'ORD-REF7-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $usdOrder = Order::create([
                'order_number' => 'ORD-REF7-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'USD',
                'subtotal' => 2500,
                'grand_total' => 2500,
            ]);

            $eurOrder = Order::create([
                'order_number' => 'ORD-REF7-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'EUR',
                'subtotal' => 1500,
                'grand_total' => 1500,
            ]);

            $gbpOrder = Order::create([
                'order_number' => 'ORD-REF7-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'GBP',
                'subtotal' => 500,
                'grand_total' => 500,
            ]);

            $myrRefund = OrderRefund::create([
                'order_id' => $myrOrder->id,
                'gateway' => 'stripe',
                'amount' => 7500,
                'currency' => 'MYR',
                'reason' => 'Test',
                'status' => RefundStatus::Completed,
            ]);

            $usdRefund = OrderRefund::create([
                'order_id' => $usdOrder->id,
                'gateway' => 'stripe',
                'amount' => 2500,
                'currency' => 'USD',
                'reason' => 'Test',
                'status' => RefundStatus::Completed,
            ]);

            $eurRefund = OrderRefund::create([
                'order_id' => $eurOrder->id,
                'gateway' => 'stripe',
                'amount' => 1500,
                'currency' => 'EUR',
                'reason' => 'Test',
                'status' => RefundStatus::Completed,
            ]);

            $gbpRefund = OrderRefund::create([
                'order_id' => $gbpOrder->id,
                'gateway' => 'stripe',
                'amount' => 500,
                'currency' => 'GBP',
                'reason' => 'Test',
                'status' => RefundStatus::Completed,
            ]);

            expect($myrRefund->getFormattedAmount())->toBe('RM75.00');
            expect($usdRefund->getFormattedAmount())->toBe('$25.00');
            expect($eurRefund->getFormattedAmount())->toBe('€15.00');
            expect($gbpRefund->getFormattedAmount())->toBe('£5.00');
        });
    });
});

it('rejects negative refund amounts before changing accounting totals', function (): void {
    $order = Order::factory()->create();
    $attributes = [
        'gateway' => 'manual',
        'currency' => $order->currency,
        'reason' => 'Customer request',
        'status' => RefundStatus::Pending,
    ];

    expect(fn () => $order->refunds()->create([...$attributes, 'amount' => -100]))
        ->toThrow(InvalidArgumentException::class, 'non-negative');

    $refund = $order->refunds()->create([...$attributes, 'amount' => 100]);

    expect(fn () => $refund->update(['amount' => -100]))
        ->toThrow(InvalidArgumentException::class, 'non-negative')
        ->and($refund->refresh()->amount)->toBe(100)
        ->and($order->refresh()->getTotalPendingRefunded())->toBe(100);
});
