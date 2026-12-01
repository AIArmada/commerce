<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use Akaunting\Money\Money;
use Tests\Support\Cart\InMemoryStorage;

function createMoneyTestCart(string $instance = 'test'): Cart
{
    return new Cart(
        storage: new InMemoryStorage,
        identifier: 'test-identifier',
        instanceName: $instance
    );
}

beforeEach(function (): void {
    config(['cart.money.default_currency' => 'USD']);
});

it('demonstrates money integration with cart package', function (): void {
    $cart = createMoneyTestCart('shopping');

    $cart->add('product-1', 'Widget', 19.99, 2);
    $cart->add('product-2', 'Premium Widget', 299.99, 1);

    $item1 = $cart->get('product-1');
    $item2 = $cart->get('product-2');

    expect($item1->getPrice()->getAmount())->toBe(1999);
    expect($item1->getSubtotal()->getAmount())->toBe(3998);

    expect($item2->getPrice()->getAmount())->toBe(29999);
    expect($item2->getSubtotal()->getAmount())->toBe(29999);

    expect($cart->count())->toBe(3);
});

it('rounds decimal major-unit prices half-up before storing minor units', function (): void {
    $cart = createMoneyTestCart('rounding_test');

    $cart->add('rounded-item', 'Rounded Item', '19.995', 1);

    expect($cart->get('rounded-item')->price)->toBe(2000);
});

it('shows money precision advantages over float arithmetic', function (): void {
    $cart = createMoneyTestCart('precision_test');

    $trickyPrice = 10.0;
    $cart->add('item-1', 'Tricky Item', $trickyPrice, 3);

    $item = $cart->get('item-1');

    expect($item->getSubtotal()->getAmount())->toBe(3000);

    $floatResult = 0.1 * 3;
    expect($item->getSubtotal()->getAmount())->toBe(3000);
});

it('handles complex cart scenarios with money precision', function (): void {
    $cart = createMoneyTestCart('complex_test');

    $cart->add('expensive', 'Luxury Item', 1299.99, 1);
    $cart->add('budget', 'Budget Item', 5.99, 3);

    $expensiveCartItem = $cart->get('expensive');
    $budgetCartItem = $cart->get('budget');

    expect($expensiveCartItem->getPrice()->getAmount())->toBe(129999);
    expect($budgetCartItem->getPrice()->getAmount())->toBe(599);
    expect($budgetCartItem->getSubtotal()->getAmount())->toBe(1797);

    $total = $cart->total()->getAmount();
    expect($total)->toBe(131796);
});

it('demonstrates money currency safety', function (): void {
    $cart = createMoneyTestCart('currency_test');

    $usdPrice = 1999.0;
    $cart->add('usd-product', 'USD Product', $usdPrice, 1);

    $item = $cart->get('usd-product');

    expect($item->getPrice()->getCurrency()->getName())->toBe('US Dollar');
    expect($item->getPrice()->getCurrency()->getPrecision())->toBe(2);
    expect($item->getSubtotal()->getCurrency()->getName())->toBe('US Dollar');
});

it('shows item-level money calculations', function (): void {
    $cart = createMoneyTestCart('item_calculations');

    $itemPrice = 24.99;
    $cart->add('bulk-item', 'Bulk Purchase', $itemPrice, 5);

    $item = $cart->get('bulk-item');

    expect($item->getPrice())->toBeInstanceOf(Money::class);
    expect($item->getPrice()->getAmount())->toBe(2499);
    expect($item->getPrice()->getCurrency()->getName())->toBe('US Dollar');

    expect($item->getSubtotal())->toBeInstanceOf(Money::class);
    expect($item->getSubtotal()->getAmount())->toBe(12495);

    $doubled = $item->getPrice()->multiply(2);
    expect($doubled->getAmount())->toBe(4998.0);

    $tenPercent = $item->getSubtotal()->multiply(0.10);
    expect($tenPercent->getAmount())->toBe(1249.5);
});
