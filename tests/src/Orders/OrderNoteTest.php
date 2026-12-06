<?php

declare(strict_types=1);

use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderNote;
use AIArmada\Orders\States\Created;

describe('OrderNote Model', function (): void {
    describe('OrderNote Scopes', function (): void {
        it('persists related notes and scopes each visibility', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-NOTE3-' . uniqid(),
                'status' => Created::class,
                'currency' => 'MYR',
                'subtotal' => 5000,
                'grand_total' => 5000,
            ]);

            $internal = OrderNote::create([
                'order_id' => $order->id,
                'content' => 'Internal note for staff',
                'visibility' => 'internal',
            ]);

            $customer = OrderNote::create([
                'order_id' => $order->id,
                'content' => 'Customer visible update',
                'visibility' => 'customer',
            ]);

            $internalNotes = OrderNote::internal()->where('order_id', $order->id)->get();
            $customerNotes = OrderNote::customerVisible()->where('order_id', $order->id)->get();

            expect($internal->refresh()->content)->toBe('Internal note for staff')
                ->and($customer->refresh()->content)->toBe('Customer visible update')
                ->and($internal->order->id)->toBe($order->id)
                ->and($customer->order->id)->toBe($order->id)
                ->and($internalNotes)->toHaveCount(1)
                ->and($internalNotes->first()->id)->toBe($internal->id)
                ->and($internalNotes->first()->visibility)->toBe('internal')
                ->and($customerNotes)->toHaveCount(1)
                ->and($customerNotes->first()->id)->toBe($customer->id)
                ->and($customerNotes->first()->visibility)->toBe('customer');
        });
    });
});
