<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Services\CartConditionResolver;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Cashier\Checkout\CartCheckoutBuilder;
use AIArmada\Cashier\Contracts\CheckoutBuilderContract;
use AIArmada\Cashier\Contracts\CheckoutContract;
use AIArmada\Cashier\Contracts\DynamicCheckoutBuilderContract;
use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Exceptions\CheckoutException;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use AIArmada\Inventory\Features\Reservations\Api\CartStockAllocation;
use AIArmada\Inventory\Features\Reservations\Api\CartStockValidation;

uses(CashierTestCase::class);

it('uses checkout inventory settings as the canonical cart checkout configuration', function (): void {
    config()->set('checkout.integrations.inventory.enabled', false);
    config()->set('checkout.integrations.inventory.reservation_ttl', 601);
    config()->set('checkout.integrations.inventory.validate_stock', false);

    $builder = new CartCheckoutBuilder(
        new Cart(
            new InMemoryStorage,
            'cart-configuration-test',
            events: null,
            conditionResolver: new CartConditionResolver,
        ),
        Mockery::mock(GatewayContract::class),
    );

    $reflection = new ReflectionClass($builder);

    expect($reflection->getProperty('allocateInventory')->getValue($builder))->toBeFalse()
        ->and($reflection->getProperty('inventoryTtl')->getValue($builder))->toBe(11)
        ->and($reflection->getProperty('validateStock')->getValue($builder))->toBeFalse()
        ->and(config('cashier.cart'))->not->toHaveKeys([
            'allocate_inventory',
            'inventory_ttl_minutes',
            'validate_stock',
            'failure_mode',
            'retry_window_minutes',
            'hard_failure_codes',
        ]);
});

it('rejects inventory allocation when the cart has no persisted identity', function (): void {
    config()->set('checkout.integrations.inventory.enabled', true);

    app()->instance(
        CartStockAllocation::class,
        Mockery::mock(CartStockAllocation::class),
    );

    $customer = new User;
    $customer->forceFill(['id' => 1, 'name' => 'Cart customer', 'email' => 'cart-customer@example.com']);
    $customer->exists = true;

    $gateway = Mockery::mock(GatewayContract::class);
    $gateway->shouldNotReceive('checkout');

    $builder = new CartCheckoutBuilder(
        new Cart(
            new InMemoryStorage,
            'unpersisted-checkout',
            events: null,
            conditionResolver: new CartConditionResolver,
        ),
        $gateway,
    );

    expect(fn () => $builder->customer($customer)->process())
        ->toThrow(CheckoutException::class, 'persisted cart');
});

it('permits non-allocating checkout without a persisted cart', function (): void {
    $customer = new User;
    $customer->forceFill(['id' => 2, 'name' => 'Cart customer 2', 'email' => 'cart-customer-2@example.com']);
    $customer->exists = true;

    $checkout = Mockery::mock(CheckoutContract::class);
    $checkoutBuilder = Mockery::mock(CheckoutBuilderContract::class);
    $checkoutBuilder->shouldReceive('mode')->once()->andReturnSelf();
    $checkoutBuilder->shouldReceive('metadata')->once();
    $checkoutBuilder->shouldReceive('create')->once()->andReturn($checkout);

    $gateway = Mockery::mock(GatewayContract::class);
    $gateway->shouldReceive('checkout')->once()->with($customer)->andReturn($checkoutBuilder);

    $builder = new CartCheckoutBuilder(
        new Cart(
            new InMemoryStorage,
            'non-allocating-checkout',
            events: null,
            conditionResolver: new CartConditionResolver,
        ),
        $gateway,
    );

    $result = $builder
        ->customer($customer)
        ->withoutInventoryAllocation()
        ->validateStock(false)
        ->process();

    expect($result)->toBe($checkout);
});

it('validates and reserves the explicit checkout cart through inventory contracts without an ambient cart manager', function (): void {
    config()->set('checkout.integrations.inventory.enabled', true);
    config()->set('checkout.integrations.inventory.validate_stock', true);
    config()->set('checkout.integrations.inventory.reservation_ttl', 601);

    $cart = new Cart(
        new InMemoryStorage(new ArrayObject([
            'explicit-checkout:default' => ['id' => 'explicit-cart-id'],
        ])),
        'explicit-checkout',
        events: null,
        conditionResolver: new CartConditionResolver,
    );

    $validation = Mockery::mock(CartStockValidation::class);
    $validation->shouldReceive('validate')->once()->with($cart)->andReturn(['available' => true, 'issues' => []]);
    app()->instance(CartStockValidation::class, $validation);

    $allocation = Mockery::mock(CartStockAllocation::class);
    $allocation->shouldReceive('reserve')->once()->with($cart, 11);
    app()->instance(CartStockAllocation::class, $allocation);

    $customer = User::query()->create(['name' => 'Explicit Cart Customer', 'email' => 'explicit-cart@example.com']);
    $checkout = Mockery::mock(CheckoutContract::class);
    $checkoutBuilder = Mockery::mock(CheckoutBuilderContract::class);
    $checkoutBuilder->shouldReceive('mode')->once()->andReturnSelf();
    $checkoutBuilder->shouldReceive('metadata')->once();
    $checkoutBuilder->shouldReceive('create')->once()->andReturn($checkout);
    $gateway = Mockery::mock(GatewayContract::class);
    $gateway->shouldReceive('checkout')->once()->with($customer)->andReturn($checkoutBuilder);

    expect((new CartCheckoutBuilder($cart, $gateway))->customer($customer)->process())->toBe($checkout);
});

it('forwards attribute-declared line taxes in dynamic checkout products and metadata', function (): void {
    $cart = new Cart(
        new InMemoryStorage,
        'dynamic-tax-checkout',
        events: null,
        conditionResolver: new CartConditionResolver,
    );
    $cart->add('sku-1', 'Widget', 1000, 2);
    $cart->add('sku-2', 'Gadget', 500, 1);
    $cart->add('sku-3', 'Taxed Widget', 1000, 2, ['tax_percent' => 8.0]);

    $products = [];
    $metadata = [];
    $discount = 0;

    $dynamic = Mockery::mock(DynamicCheckoutBuilderContract::class);
    $dynamic->shouldReceive('product')->andReturnUsing(function (string $name, int $price, int $quantity = 1) use (&$products, $dynamic): DynamicCheckoutBuilderContract {
        $products[] = compact('name', 'price', 'quantity');

        return $dynamic;
    });
    $dynamic->shouldReceive('discount')->andReturnUsing(function (int $amount) use (&$discount, $dynamic): DynamicCheckoutBuilderContract {
        $discount = $amount;

        return $dynamic;
    });
    $dynamic->shouldReceive('metadata')->once()->andReturnUsing(function (array $value) use (&$metadata, $dynamic): DynamicCheckoutBuilderContract {
        $metadata = $value;

        return $dynamic;
    });
    $dynamic->shouldReceive('mode')->once()->andReturn($dynamic);
    $dynamic->shouldReceive('create')->once()->andReturn(Mockery::mock(CheckoutContract::class));

    $customer = $this->createUser();
    $gateway = Mockery::mock(GatewayContract::class);
    $gateway->shouldReceive('checkout')->once()->with($customer)->andReturn($dynamic);

    (new CartCheckoutBuilder($cart, $gateway))
        ->customer($customer)
        ->withoutInventoryAllocation()
        ->validateStock(false)
        ->process();

    $productTotal = array_sum(array_map(
        fn (array $product): int => $product['price'] * $product['quantity'],
        $products,
    )) - $discount;
    $taxLine = collect($products)->firstWhere('name', 'Tax');

    expect($productTotal)->toBe(4660)
        ->and($metadata['cart_total'] ?? null)->toBe(4660)
        ->and($taxLine)->not->toBeNull()
        ->and($taxLine['price'])->toBe(160)
        ->and($taxLine['quantity'])->toBe(1);
});

it('keeps fee-only dynamic checkout adjustments out of the tax line', function (): void {
    $cart = new Cart(
        new InMemoryStorage,
        'dynamic-fee-checkout',
        events: null,
        conditionResolver: new CartConditionResolver,
    );
    $cart->add('sku-1', 'Widget', 1000, 2);
    $cart->add('sku-2', 'Gadget', 500, 1);
    $cart->addFee('Processing Fee', '5.00');

    $products = [];
    $metadata = [];
    $discount = 0;
    $dynamic = cashierCaptureDynamicCheckoutBuilder($products, $metadata, $discount);

    $customer = $this->createUser();
    $gateway = Mockery::mock(GatewayContract::class);
    $gateway->shouldReceive('checkout')->once()->with($customer)->andReturn($dynamic);

    (new CartCheckoutBuilder($cart, $gateway))
        ->customer($customer)
        ->withoutInventoryAllocation()
        ->validateStock(false)
        ->process();

    $productTotal = array_sum(array_map(
        fn (array $product): int => $product['price'] * $product['quantity'],
        $products,
    )) - $discount;

    expect($productTotal)->toBe(3000)
        ->and($metadata['cart_total'] ?? null)->toBe(3000)
        ->and(collect($products)->firstWhere('name', 'Tax'))->toBeNull()
        ->and(collect($products)->firstWhere('name', 'Adjustments')['price'] ?? null)->toBe(500);
});

it('separates condition and attribute taxes from fees in dynamic checkout', function (): void {
    $cart = new Cart(
        new InMemoryStorage,
        'dynamic-fee-tax-checkout',
        events: null,
        conditionResolver: new CartConditionResolver,
    );
    $cart->add('sku-1', 'Widget', 1000, 2);
    $cart->add('sku-2', 'Gadget', 500, 1);
    $cart->add('sku-3', 'Taxed Widget', 1000, 2, ['tax_percent' => 8.0]);
    $cart->addFee('Processing Fee', '5.00');
    $cart->addTax('VAT', '10%');

    $products = [];
    $metadata = [];
    $discount = 0;
    $dynamic = cashierCaptureDynamicCheckoutBuilder($products, $metadata, $discount);

    $customer = $this->createUser();
    $gateway = Mockery::mock(GatewayContract::class);
    $gateway->shouldReceive('checkout')->once()->with($customer)->andReturn($dynamic);

    (new CartCheckoutBuilder($cart, $gateway))
        ->customer($customer)
        ->withoutInventoryAllocation()
        ->validateStock(false)
        ->process();

    $productTotal = array_sum(array_map(
        fn (array $product): int => $product['price'] * $product['quantity'],
        $products,
    )) - $discount;

    expect($productTotal)->toBe(5610)
        ->and($metadata['cart_total'] ?? null)->toBe(5610)
        ->and(collect($products)->firstWhere('name', 'Tax')['price'] ?? null)->toBe(610)
        ->and(collect($products)->firstWhere('name', 'Adjustments')['price'] ?? null)->toBe(500);
});

function cashierCaptureDynamicCheckoutBuilder(array &$products, array &$metadata, int &$discount): DynamicCheckoutBuilderContract
{
    $dynamic = Mockery::mock(DynamicCheckoutBuilderContract::class);
    $dynamic->shouldReceive('product')->andReturnUsing(function (string $name, int $price, int $quantity = 1) use (&$products, $dynamic): DynamicCheckoutBuilderContract {
        $products[] = compact('name', 'price', 'quantity');

        return $dynamic;
    });
    $dynamic->shouldReceive('discount')->andReturnUsing(function (int $amount) use (&$discount, $dynamic): DynamicCheckoutBuilderContract {
        $discount = $amount;

        return $dynamic;
    });
    $dynamic->shouldReceive('metadata')->once()->andReturnUsing(function (array $value) use (&$metadata, $dynamic): DynamicCheckoutBuilderContract {
        $metadata = $value;

        return $dynamic;
    });
    $dynamic->shouldReceive('mode')->once()->andReturn($dynamic);
    $dynamic->shouldReceive('create')->once()->andReturn(Mockery::mock(CheckoutContract::class));

    return $dynamic;
}
