<?php

declare(strict_types=1);

use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\States\Completed;
use AIArmada\Orders\States\Created;

describe('OrderPayment Model', function (): void {
    describe('OrderPayment Creation', function (): void {
        it('can create a payment', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-PAY1-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $payment = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 10000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Pending,
            ]);

            expect($payment)->toBeInstanceOf(OrderPayment::class)
                ->and($payment->gateway)->toBe('stripe')
                ->and($payment->amount)->toBe(10000)
                ->and($payment->status)->toBe(PaymentStatus::Pending);
        });

        it('belongs to an order', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-PAY2-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 5000,
                'grand_total' => 5000,
            ]);

            $payment = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'manual',
                'amount' => 5000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Completed,
            ]);

            expect($payment->order->id)->toBe($order->id);
        });

        it('rejects a duplicate non-null transaction identity at the application boundary', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-PAY-DUP-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 5000,
                'grand_total' => 5000,
            ]);

            OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'transaction_id' => 'txn_duplicate_guard',
                'amount' => 5000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Completed,
            ]);

            expect(fn () => OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'transaction_id' => 'txn_duplicate_guard',
                'amount' => 5000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Completed,
            ]))->toThrow(InvalidArgumentException::class);
        });

        it('allows multiple payments while transaction identity is null', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-PAY-NULL-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 5000,
                'grand_total' => 5000,
            ]);

            $first = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'manual',
                'transaction_id' => null,
                'amount' => 2500,
                'currency' => 'MYR',
                'status' => PaymentStatus::Pending,
            ]);
            $second = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'manual',
                'transaction_id' => null,
                'amount' => 2500,
                'currency' => 'MYR',
                'status' => PaymentStatus::Pending,
            ]);

            expect($first->id)->not->toBe($second->id);
        });
    });

    describe('OrderPayment Status Helpers', function (): void {
        it('can check payment status', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-PAY3-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $pending = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 5000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Pending,
            ]);

            $completed = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 3000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Completed,
            ]);

            $failed = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 2000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Failed,
            ]);

            expect($pending->isPending())->toBeTrue()
                ->and($pending->isCompleted())->toBeFalse()
                ->and($pending->isFailed())->toBeFalse()
                ->and($pending->isRefunded())->toBeFalse();

            expect($completed->isPending())->toBeFalse()
                ->and($completed->isCompleted())->toBeTrue()
                ->and($completed->isFailed())->toBeFalse()
                ->and($completed->isRefunded())->toBeFalse();

            expect($failed->isPending())->toBeFalse()
                ->and($failed->isCompleted())->toBeFalse()
                ->and($failed->isFailed())->toBeTrue()
                ->and($failed->isRefunded())->toBeFalse();
        });
    });

    describe('OrderPayment Actions', function (): void {
        it('can mark payment as completed', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-PAY4-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $payment = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 10000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Pending,
            ]);

            $payment->status = PaymentStatus::Completed;
            $payment->transaction_id = 'txn_123';
            $payment->paid_at = now();
            $payment->save();

            expect($payment->status)->toBe(PaymentStatus::Completed)
                ->and($payment->transaction_id)->toBe('txn_123')
                ->and($payment->paid_at)->not->toBeNull();
        });

        it('can mark payment as failed', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-PAY5-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $payment = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'stripe',
                'amount' => 10000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Pending,
            ]);

            $payment->status = PaymentStatus::Failed;
            $payment->failure_reason = 'Card declined';
            $payment->failed_at = now();
            $payment->save();

            expect($payment->status)->toBe(PaymentStatus::Failed)
                ->and($payment->failure_reason)->toBe('Card declined');
        });

        it('keeps paid total aligned when a completed payment amount is reduced to zero', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-PAY-ZERO-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $payment = OrderPayment::create([
                'order_id' => $order->id,
                'gateway' => 'manual',
                'amount' => 10000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Completed,
            ]);

            $order->refresh();
            expect($order->getTotalPaid())->toBe(10000);

            $payment->update(['amount' => 0]);
            $order->refresh();

            expect($order->getTotalPaid())->toBe(0);
        });
    });

    describe('OrderPayment Formatting', function (): void {
        it('can format amount in different currencies', function (): void {
            $myrOrder = Order::create([
                'order_number' => 'ORD-PAY6-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $usdOrder = Order::create([
                'order_number' => 'ORD-PAY6-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'USD',
                'subtotal' => 5000,
                'grand_total' => 5000,
            ]);

            $eurOrder = Order::create([
                'order_number' => 'ORD-PAY6-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'EUR',
                'subtotal' => 7500,
                'grand_total' => 7500,
            ]);

            $gbpOrder = Order::create([
                'order_number' => 'ORD-PAY6-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'GBP',
                'subtotal' => 2500,
                'grand_total' => 2500,
            ]);

            $myrPayment = OrderPayment::create([
                'order_id' => $myrOrder->id,
                'gateway' => 'stripe',
                'amount' => 10000,
                'currency' => 'MYR',
                'status' => PaymentStatus::Completed,
            ]);

            $usdPayment = OrderPayment::create([
                'order_id' => $usdOrder->id,
                'gateway' => 'stripe',
                'amount' => 5000,
                'currency' => 'USD',
                'status' => PaymentStatus::Completed,
            ]);

            $eurPayment = OrderPayment::create([
                'order_id' => $eurOrder->id,
                'gateway' => 'stripe',
                'amount' => 7500,
                'currency' => 'EUR',
                'status' => PaymentStatus::Completed,
            ]);

            $gbpPayment = OrderPayment::create([
                'order_id' => $gbpOrder->id,
                'gateway' => 'stripe',
                'amount' => 2500,
                'currency' => 'GBP',
                'status' => PaymentStatus::Completed,
            ]);

            expect($myrPayment->getFormattedAmount())->toBe('RM100.00');
            expect($usdPayment->getFormattedAmount())->toBe('$50.00');
            expect($eurPayment->getFormattedAmount())->toBe('€75.00');
            expect($gbpPayment->getFormattedAmount())->toBe('£25.00');
        });
    });
});

it('keeps gross receipts stable when a completed payment becomes refunded', function (): void {
    $order = Order::factory()->create();
    $payment = $order->payments()->create([
        'gateway' => 'manual',
        'amount' => 5000,
        'currency' => $order->currency,
        'status' => PaymentStatus::Completed,
    ]);

    expect($order->refresh()->getTotalPaid())->toBe(5000);

    $payment->update(['status' => PaymentStatus::Refunded]);

    expect($order->refresh()->getTotalPaid())->toBe(5000);

    $payment->delete();

    expect($order->refresh()->getTotalPaid())->toBe(0);
});

it('uses the previous persisted payment status when adjusting received totals', function (): void {
    $order = Order::factory()->create();
    $payment = $order->payments()->create([
        'gateway' => 'manual',
        'amount' => 5000,
        'currency' => $order->currency,
        'status' => PaymentStatus::Pending,
    ]);

    expect($order->refresh()->getTotalPaid())->toBe(0);

    $payment->update(['status' => PaymentStatus::Completed]);
    expect($order->refresh()->getTotalPaid())->toBe(5000);

    $payment->update(['status' => PaymentStatus::Refunded]);
    expect($order->refresh()->getTotalPaid())->toBe(5000);

    $payment->update(['status' => PaymentStatus::Completed]);
    expect($order->refresh()->getTotalPaid())->toBe(5000);

    $payment->update(['status' => PaymentStatus::Failed]);
    expect($order->refresh()->getTotalPaid())->toBe(0);
});

it('rejects negative payment amounts before changing accounting totals', function (): void {
    $order = Order::factory()->create();
    $attributes = [
        'gateway' => 'manual',
        'currency' => $order->currency,
        'status' => PaymentStatus::Completed,
    ];

    expect(fn () => $order->payments()->create([...$attributes, 'amount' => -100]))
        ->toThrow(InvalidArgumentException::class, 'non-negative');

    $payment = $order->payments()->create([...$attributes, 'amount' => 100]);

    expect(fn () => $payment->update(['amount' => -100]))
        ->toThrow(InvalidArgumentException::class, 'non-negative')
        ->and($payment->refresh()->amount)->toBe(100)
        ->and($order->refresh()->getTotalPaid())->toBe(100);
});
