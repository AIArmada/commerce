<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Cart\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cart\Services\CartConditionResolver;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Cashier\Checkout\CartCheckoutBuilder;
use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Contracts\PaymentContract;
use AIArmada\Cashier\Events\PaymentFailed;
use AIArmada\Cashier\Events\PaymentSucceeded;
use AIArmada\Cashier\Support\CartIntegrationRegistrar;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use AIArmada\Inventory\Features\Reservations\Api\CartStockAllocation;
use AIArmada\Inventory\Features\Reservations\Api\CartStockReservations;
use Illuminate\Support\Facades\Log;

uses(CashierTestCase::class);

it('commits inventory against the persisted cart identity from getById', function (): void {
    config()->set('cashier.cart.metadata_key', 'cart_ref');
    config()->set('cashier.cart.order_id_key', 'order_ref');
    config()->set('cashier.cart.clear_on_success', false);

    $inventory = new class implements CartStockReservations
    {
        /** @var list<array{cart: string, order: string|null}> */
        public array $commits = [];

        public function releaseAllForCart(string $cartId): int
        {
            return 0;
        }

        public function commit(string $cartId, ?string $orderId = null): array
        {
            $this->commits[] = ['cart' => $cartId, 'order' => $orderId];

            return [];
        }
    };
    app()->instance(CartStockReservations::class, $inventory);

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

it('commits inventory and retains a persisted cart when clear_on_success is disabled', function (): void {
    config()->set('cashier.cart.clear_on_success', false);
    config()->set('checkout.integrations.inventory.release_on_failure', true);

    $inventory = new class implements CartStockReservations
    {
        /** @var list<string> */
        public array $commits = [];

        public function releaseAllForCart(string $cartId): int
        {
            return 0;
        }

        public function commit(string $cartId, ?string $orderId = null): array
        {
            $this->commits[] = $cartId;

            return [];
        }
    };
    app()->instance(CartStockReservations::class, $inventory);

    $cart = new Cart(
        new InMemoryStorage(new ArrayObject([
            'retained-cart:default' => ['id' => 'retained-cart-id'],
        ])),
        'retained-cart',
        events: null,
        conditionResolver: new CartConditionResolver,
    );

    $manager = Mockery::mock(CartManagerInterface::class);
    $manager->shouldReceive('getById')->once()->with('retained-cart-id')->andReturn($cart);
    app()->instance('cart', $manager);

    $recording = Mockery::mock(CartConversionRecording::class);
    $recording->shouldReceive('record')->once();
    app()->instance(CartConversionRecording::class, $recording);

    $payment = Mockery::mock(PaymentContract::class);
    $payment->shouldReceive('metadata')->andReturn(['cart_id' => 'retained-cart-id']);
    $payment->shouldReceive('id')->andReturn('payment-retained');
    $payment->shouldReceive('rawAmount')->andReturn(2500);
    $payment->shouldReceive('currency')->andReturn('MYR');
    $payment->shouldReceive('gateway')->andReturn('stripe');

    event(new PaymentSucceeded($payment, 'stripe'));

    expect($inventory->commits)->toBe(['retained-cart-id'])
        ->and($cart->exists())->toBeTrue();
});

it('does not release inventory for a cart id that is not persisted in the current owner scope', function (): void {
    config()->set('checkout.integrations.inventory.release_on_failure', true);

    $inventory = new class implements CartStockReservations
    {
        /** @var list<string> */
        public array $releases = [];

        public function commit(string $cartId, ?string $orderId = null): array
        {
            return [];
        }

        public function releaseAllForCart(string $cartId): int
        {
            $this->releases[] = $cartId;

            return 0;
        }
    };
    app()->instance(CartStockReservations::class, $inventory);

    $manager = Mockery::mock(CartManagerInterface::class);
    $manager->shouldReceive('getById')->once()->with('foreign-cart-id')->andReturnNull();
    app()->instance('cart', $manager);

    $payment = Mockery::mock(PaymentContract::class);
    $payment->shouldReceive('metadata')->andReturn(['cart_id' => 'foreign-cart-id']);

    event(new PaymentFailed($payment, 'stripe'));

    expect($inventory->releases)->toBe([]);
});

it('keeps the original gateway exception when inventory cleanup fails', function (): void {
    config()->set('checkout.integrations.inventory.enabled', true);
    config()->set('checkout.integrations.inventory.validate_stock', false);

    $cart = new Cart(
        new InMemoryStorage(new ArrayObject([
            'cleanup-cart:default' => ['id' => 'cleanup-cart-id'],
        ])),
        'cleanup-cart',
        events: null,
        conditionResolver: new CartConditionResolver,
    );

    $inventory = new class implements CartStockReservations
    {
        public function commit(string $cartId, ?string $orderId = null): array
        {
            return [];
        }

        public function releaseAllForCart(string $cartId): int
        {
            throw new RuntimeException('cleanup exploded');
        }
    };
    app()->instance(CartStockReservations::class, $inventory);

    $allocation = Mockery::mock(CartStockAllocation::class);
    $allocation->shouldReceive('reserve')->once()->with($cart, Mockery::type('int'));
    app()->instance(CartStockAllocation::class, $allocation);

    $gateway = Mockery::mock(GatewayContract::class);
    $gateway->shouldReceive('name')->andReturn('stripe');
    $gateway->shouldReceive('checkout')->once()->andThrow(new RuntimeException('gateway exploded'));

    $customer = User::query()->create([
        'name' => 'Checkout Customer',
        'email' => 'checkout-cleanup@example.com',
    ]);

    Log::shouldReceive('error')->once()->withArgs(
        fn (string $message): bool => str_contains($message, 'cleanup failed')
    );

    $builder = new CartCheckoutBuilder($cart, $gateway);
    $builder->customer($customer);

    expect(fn () => $builder->process())->toThrow(RuntimeException::class, 'gateway exploded');
});
