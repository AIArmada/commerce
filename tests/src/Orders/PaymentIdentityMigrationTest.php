<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

it('includes the hardened payment identity index in the owning create migration', function (): void {
    expect(Schema::hasIndex('order_payments', 'order_payments_order_gateway_transaction_non_null_unique'))->toBeTrue()
        ->and(Schema::hasIndex('order_payments', 'order_payments_order_gateway_transaction_unique'))->toBeFalse();
});
