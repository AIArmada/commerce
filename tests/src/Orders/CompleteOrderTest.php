<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderCompleted;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Completed;
use AIArmada\Orders\States\Processing;

beforeEach(function (): void {
    config()->set('orders.owner.enabled', false);
    config()->set('orders.owner.auto_assign_on_create', false);
});

describe('CompleteOrder', function (): void {
    it('completes an order and merges persisted completion metadata', function (): void {
        $order = Order::create([
            'order_number' => 'ORD-CMP-META-' . uniqid(),
            'status' => Processing::class,
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
            'metadata' => ['existing' => 'value'],
        ]);

        $result = OwnerContext::withOwner(null, fn (): Order => (new OrderCompleted($order, ['note' => 'All good']))->handle());

        expect($result)->toBe($order);

        $order->refresh();

        expect($order->status)->toBeInstanceOf(Completed::class)
            ->and($order->metadata['existing'])->toBe('value')
            ->and($order->metadata['completion'])->toHaveKey('completed_at')
            ->and($order->metadata['completion']['metadata']['note'])->toBe('All good');
    });
});
