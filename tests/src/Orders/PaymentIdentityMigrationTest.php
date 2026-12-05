<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

it('includes the hardened payment identity index in the owning create migration', function (): void {
    $table = 'order_payments_unique_fixture';
    $previous = config('orders.database.tables.order_payments');
    config()->set('orders.database.tables.order_payments', $table);

    try {
        $migration = require dirname(__DIR__, 3) . '/packages/orders/database/migrations/2002_04_01_000003_create_order_payments_table.php';
        $migration->up();

        expect(Schema::hasIndex($table, $table . '_order_gateway_transaction_non_null_unique'))->toBeTrue()
            ->and(Schema::hasIndex($table, 'order_payments_order_gateway_transaction_unique'))->toBeFalse();
    } finally {
        Schema::dropIfExists($table);
        config()->set('orders.database.tables.order_payments', $previous);
    }
});
