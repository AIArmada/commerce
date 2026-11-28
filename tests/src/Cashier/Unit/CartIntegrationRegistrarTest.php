<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Cart\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cart\Services\CartConditionResolver;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Cashier\Contracts\PaymentContract;
use AIArmada\Cashier\Events\PaymentSucceeded;
use AIArmada\Cashier\Support\CartIntegrationRegistrar;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Inventory\Services\Stock\InventoryAllocationService;

uses(CashierTestCase::class);

it('commits inventory against the persisted cart identity from getById', function (): void {
    config()->set('cashier.cart.metadata_key', 'cart_ref');
    config()->set('cashier.cart.order_id_key', 'order_ref');
    config()->set('cashier.cart.clear_on_success', false);

    $inventory = new class
    {
        /** @var list<array{cart: string, order: string|null}> */
        public array $commits = [];

        public function commit(string $cartId, ?string $orderId = null): array
        {
            $this->commits[] = ['cart' => $cartId, 'order' => $orderId];

            return [];
        }
    };
    app()->instance(InventoryAllocationService::class, $inventory);

    $cart = new Cart(
        new InMemoryStorage(new ArrayObject([
            'metadata-cart:default' => ['id' => 'persisted-cart-id'],
        ])),
        'metadata-cart',
        events: null,
        conditionResolver: new CartConditionResolver,
    );

    $manager = Mockery::mock(CartManagerInterface::class);
    $manager->shouldReceive('getById')->once()->with('metadata-cart-id')->andReturn($cart);
    app()->instance('cart', $manager);

    $recording = Mockery::mock(CartConversionRecording::class);
    $recording->shouldReceive('record')->once();
    app()->instance(CartConversionRecording::class, $recording);

    $payment = Mockery::mock(PaymentContract::class);
    $payment->shouldReceive('metadata')->andReturn([
        'cart_ref' => 'metadata-cart-id',
        'order_ref' => 'order-1',
    ]);
    $payment->shouldReceive('id')->andReturn('payment-1');
    $payment->shouldReceive('rawAmount')->andReturn(2500);
    $payment->shouldReceive('currency')->andReturn('MYR');
    $payment->shouldReceive('gateway')->andReturn('stripe');

    $registrar = app(CartIntegrationRegistrar::class);
    $method = new ReflectionMethod($registrar, 'handlePaymentSuccess');
    $method->invoke($registrar, new PaymentSucceeded($payment, 'stripe'));

    expect($inventory->commits)->toBe([
        ['cart' => 'persisted-cart-id', 'order' => 'order-1'],
    ]);
});

it('falls back to the canonical cart metadata key when it is blank', function (): void {
    config()->set('cashier.cart.metadata_key', '   ');
    config()->set('cashier.cart.clear_on_success', false);

    $cart = new Cart(
        new InMemoryStorage(new ArrayObject([
            'cart-id:default' => ['id' => 'persisted-cart-id'],
        ])),
        'cart-id',
        events: null,
        conditionResolver: new CartConditionResolver,
    );

    $manager = Mockery::mock(CartManagerInterface::class);
    $manager->shouldReceive('getById')->once()->with('cart-id')->andReturn($cart);
    app()->instance('cart', $manager);

    $recording = Mockery::mock(CartConversionRecording::class);
    $recording->shouldReceive('record')->once();
    app()->instance(CartConversionRecording::class, $recording);

    $payment = Mockery::mock(PaymentContract::class);
    $payment->shouldReceive('metadata')->andReturn(['cart_id' => 'cart-id']);
    $payment->shouldReceive('id')->andReturn('payment-2');
    $payment->shouldReceive('rawAmount')->andReturn(1000);
    $payment->shouldReceive('currency')->andReturn('MYR');
    $payment->shouldReceive('gateway')->andReturn('stripe');

    $registrar = app(CartIntegrationRegistrar::class);
    $method = new ReflectionMethod($registrar, 'handlePaymentSuccess');
    $method->invoke($registrar, new PaymentSucceeded($payment, 'stripe'));

    expect(true)->toBeTrue();
});
