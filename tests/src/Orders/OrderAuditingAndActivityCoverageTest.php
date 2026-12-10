<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\Models\OrderNote;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\Models\OrderRefund;
use OwenIt\Auditing\Contracts\Auditable;

it('order and financial child models are auditable and activity loggable', function (): void {
    foreach ([Order::class, OrderPayment::class, OrderRefund::class, OrderItem::class] as $model) {
        $traits = class_uses_recursive($model);

        expect($traits)->toContain(HasCommerceAudit::class)
            ->and($traits)->toContain(LogsCommerceActivity::class)
            ->and(in_array(Auditable::class, class_implements($model), true))->toBeTrue();
    }

    expect(class_uses_recursive(OrderNote::class))->toContain(LogsCommerceActivity::class);
});

it('order model exposes the canonical address attachment surface', function (): void {
    expect(method_exists(Order::class, 'addressAttachments'))->toBeTrue()
        ->and(method_exists(Order::class, 'addresses'))->toBeTrue()
        ->and(method_exists(Order::class, 'primaryAddress'))->toBeTrue()
        ->and(method_exists(Order::class, 'addressesOfType'))->toBeTrue()
        ->and(method_exists(Order::class, 'attachAddress'))->toBeTrue()
        ->and(method_exists(Order::class, 'setPrimaryAddress'))->toBeTrue();
});
