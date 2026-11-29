<?php

declare(strict_types=1);

use AIArmada\Orders\Features\Outbox\Models\OrderOutboxMessage;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\Models\OrderNote;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\Models\OrderRefund;

it('routes every order model through the configured order connection', function (): void {
    $previous = config('orders.database.connection');
    config()->set('orders.database.connection', 'orders_split');

    try {
        foreach ([
            new Order,
            new OrderItem,
            new OrderPayment,
            new OrderRefund,
            new OrderNote,
            new OrderOutboxMessage,
        ] as $model) {
            expect($model->getConnectionName())->toBe('orders_split');
        }
    } finally {
        config()->set('orders.database.connection', $previous);
    }
});

it('lets an explicit model connection win over the package default', function (): void {
    $previous = config('orders.database.connection');
    config()->set('orders.database.connection', 'orders_split');

    try {
        $order = new class extends Order
        {
            protected $connection = 'orders_explicit';
        };

        expect($order->getConnectionName())->toBe('orders_explicit');
    } finally {
        config()->set('orders.database.connection', $previous);
    }
});

it('falls back to the default connection when no order connection is configured', function (): void {
    $previous = config('orders.database.connection');
    config()->set('orders.database.connection', null);

    try {
        expect((new Order)->getConnectionName())->toBeNull();
    } finally {
        config()->set('orders.database.connection', $previous);
    }
});
