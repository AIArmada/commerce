<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Docs\Models\Doc;
use AIArmada\Orders\Features\Documents\Actions\CreateOrderInvoiceDoc;
use AIArmada\Orders\Features\Documents\Actions\CreateOrderReceiptDoc;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrder;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrderFromCart;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use Tests\Support\Cart\InMemoryStorage;

it('folds line tax and cart tax into the order aggregate without grand total drift', function (): void {
    $cart = new Cart(new InMemoryStorage, 'tax-aggregate-cart');
    $cart->add('11111111-1111-4111-8111-000000000001', 'Taxed Item', 100.00, 1);
    $cart->addItemCondition('11111111-1111-4111-8111-000000000001', new CartCondition(
        name: 'Line Tax',
        type: 'tax',
        target: 'cart@cart_subtotal/aggregate',
        value: '+6%',
    ));
    $cart->addTax('Cart Tax', '+6%');

    $order = (new CreateOrderFromCart(new CreateOrder))->execute($cart, User::factory()->create());

    expect($order->subtotal)->toBe(10000)
        ->and($order->tax_total)->toBe(1236)
        ->and($order->grand_total)->toBe(11236)
        ->and($order->items()->firstOrFail()->unit_price)->toBe(10000)
        ->and($order->items()->firstOrFail()->tax_amount)->toBe(600)
        ->and($order->subtotal - $order->discount_total + $order->tax_total + $order->shipping_total)->toBe($order->grand_total);
});

it('issues a paid invoice and receipt with the taxed line intact', function (): void {
    $cart = new Cart(new InMemoryStorage, 'tax-document-cart');
    $cart->add('11111111-1111-4111-8111-000000000001', 'Taxed Item', 100.00, 1);
    $cart->addItemCondition('11111111-1111-4111-8111-000000000001', new CartCondition(
        name: 'Line Tax',
        type: 'tax',
        target: 'cart@cart_subtotal/aggregate',
        value: '+6%',
    ));
    $cart->addTax('Cart Tax', '+6%');

    $order = (new CreateOrderFromCart(new CreateOrder))->execute($cart, User::factory()->create());

    app(RegisterOrderPayment::class)->execute($order, 'txn-tax-aggregate', 'chip', $order->grand_total);

    $order->refresh();

    $invoiceId = app(CreateOrderInvoiceDoc::class)->execute($order, 'txn-tax-aggregate', 'chip');
    $receiptId = app(CreateOrderReceiptDoc::class)->execute($order, 'txn-tax-aggregate', 'chip');

    $invoice = Doc::query()->findOrFail($invoiceId);
    $receipt = Doc::query()->findOrFail($receiptId);

    foreach ([$invoice, $receipt] as $doc) {
        expect($doc->tax_amount_minor)->toBe(1236)
            ->and($doc->subtotal_minor)->toBe(10000)
            ->and($doc->total_minor)->toBe(11236)
            ->and(array_sum(array_column($doc->items ?? [], 'tax_amount_minor')))->toBe(1236);
    }
});
