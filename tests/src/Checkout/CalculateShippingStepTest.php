<?php

declare(strict_types=1);

use AIArmada\Cart\Facades\Cart;
use AIArmada\Checkout\Contracts\CheckoutServiceInterface;
use AIArmada\Checkout\Drivers\ShippingAdapter;
use AIArmada\Checkout\Drivers\VouchersAdapter;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Steps\ApplyDiscountsStep;
use AIArmada\Checkout\Steps\CalculateShippingStep;
use AIArmada\Vouchers\Features\CartIntegration\EntryPoints\CartWithVouchers;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;

it('uses shipping condition from cart snapshot when present', function (): void {
    Cart::setIdentifier('shipping-condition-test');
    Cart::add('sku-1', 'Test Item', 5000, 1);
    Cart::addShipping('Standard Shipping', 800, null, 'standard');

    $cartId = Cart::getId();

    $service = app(CheckoutServiceInterface::class);
    $session = $service->startCheckout($cartId);

    CheckoutSessionStore::persist($session, [
        'shipping_data' => [
            'name' => 'Test Customer',
            'line1' => '123 Test Street',
            'postcode' => '40000',
            'state' => 'Selangor',
            'country' => 'MY',
        ],
    ]);

    $step = app(CalculateShippingStep::class);
    $result = $step->handle($session);

    expect($result->isSuccessful())->toBeTrue();

    $session->refresh();
    expect($session->shipping_total)->toBe(800)
        ->and($session->shipping_data['source'])->toBe('cart_condition');
});

it('falls back to shipping adapter when no cart condition exists', function (): void {
    Cart::setIdentifier('no-condition-test');
    Cart::add('sku-1', 'Test Item', 5000, 1);

    $cartId = Cart::getId();

    $service = app(CheckoutServiceInterface::class);
    $session = $service->startCheckout($cartId);

    CheckoutSessionStore::persist($session, [
        'shipping_data' => [
            'name' => 'Test Customer',
            'line1' => '123 Test Street',
            'postcode' => '40000',
            'state' => 'Selangor',
            'country' => 'MY',
        ],
    ]);

    $step = app(CalculateShippingStep::class);
    $result = $step->handle($session);

    expect($result->isSuccessful())->toBeTrue();

    $session->refresh();
    expect($session->shipping_total)->toBeGreaterThanOrEqual(0)
        ->and($session->shipping_data['source'] ?? null)->toBe('shipping_adapter');
});

it('includes shipping condition in cart snapshot via addShipping', function (): void {
    Cart::setIdentifier('snapshot-condition-test');
    Cart::add('sku-1', 'Test Item', 5000, 2);
    Cart::addShipping('Express Shipping', 1500, null, 'express');

    $cartId = Cart::getId();

    $service = app(CheckoutServiceInterface::class);
    $session = $service->startCheckout($cartId);

    $snapshot = $session->cart_snapshot;
    $conditions = $snapshot['conditions'] ?? [];

    $shippingConditions = array_filter($conditions, fn (array $c) => ($c['type'] ?? '') === 'shipping');

    expect($shippingConditions)->not->toBeEmpty();

    $shippingCondition = array_values($shippingConditions)[0];
    expect((int) $shippingCondition['value'])->toBe(1500)
        ->and($shippingCondition['name'])->toBe('Express Shipping');
});

it('calculates grand total correctly with shipping condition', function (): void {
    Cart::setIdentifier('grand-total-test');
    Cart::add('sku-1', 'Test Item', 5000, 2);
    Cart::addShipping('Standard Shipping', 800, null, 'standard');

    $cartId = Cart::getId();

    $service = app(CheckoutServiceInterface::class);
    $session = $service->startCheckout($cartId);

    CheckoutSessionStore::persist($session, [
        'subtotal' => 10000,
        'shipping_data' => [
            'name' => 'Test Customer',
            'line1' => '123 Test Street',
            'postcode' => '40000',
            'state' => 'Selangor',
            'country' => 'MY',
        ],
    ]);

    $step = app(CalculateShippingStep::class);
    $step->handle($session);

    $session->refresh();
    expect($session->shipping_total)->toBe(800)
        ->and($session->grand_total)->toBe(10800);
});

it('waives shipping when a free shipping voucher allocation is committed', function (): void {
    Cart::setIdentifier('free-shipping-step-test');
    Cart::add('sku-1', 'Test Item', 5000, 1);
    Cart::addShipping('Standard Shipping', 800, null, 'standard');

    $service = app(CheckoutServiceInterface::class);
    $session = $service->startCheckout(Cart::getId());

    CheckoutSessionStore::persist($session, [
        'subtotal' => 5000,
        'discount_data' => [
            'allocations' => [[
                'provider_key' => 'vouchers',
                'candidate_key' => 'voucher:FREESHIP',
                'requested_amount' => 0,
                'code' => 'FREESHIP',
                'meta' => ['voucher_id' => 'voucher-1', 'free_shipping' => true],
            ]],
            'commitments' => [[
                'provider_key' => 'vouchers',
                'candidate_key' => 'voucher:FREESHIP',
                'applied_amount' => 0,
                'reservation_token' => 'FREESHIP',
                'meta' => ['voucher_id' => 'voucher-1', 'free_shipping' => true],
            ]],
        ],
    ]);

    $result = app(CalculateShippingStep::class)->handle($session);

    expect($result->isSuccessful())->toBeTrue();

    $session->refresh();
    expect($session->shipping_total)->toBe(0)
        ->and($session->grand_total)->toBe(5000)
        ->and($session->shipping_data['free_shipping_voucher'] ?? false)->toBeTrue();
});

it('uses the published jnt shipping origin configuration', function (): void {
    config()->set('jnt.shipping.origin', [
        'name' => 'JNT Warehouse',
        'phone' => '60123456789',
        'address' => '1 Logistics Road',
        'post_code' => '40150',
        'city' => 'Shah Alam',
        'state' => 'Selangor',
        'country_code' => 'MYS',
    ]);

    $adapter = app(ShippingAdapter::class);
    $method = new ReflectionMethod($adapter, 'getOriginData');
    $origin = $method->invoke($adapter);

    expect($origin)->toMatchArray([
        'name' => 'JNT Warehouse',
        'phone' => '60123456789',
        'line1' => '1 Logistics Road',
        'postcode' => '40150',
        'city' => 'Shah Alam',
        'state' => 'Selangor',
        'country' => 'MYS',
    ]);
});

function checkoutSessionWithVouchers(array $voucherCodes, int $subtotal = 5000, int $shipping = 800): CheckoutSession
{
    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();

    Cart::add('shipping-voucher-sku', 'Shipping Voucher Item', $subtotal, 1);
    Cart::addShipping('Standard Shipping', $shipping, null, 'standard');
    Cart::setMetadata('voucher_codes', $voucherCodes);

    $session = app(CheckoutServiceInterface::class)->startCheckout((string) Cart::getId());
    CheckoutSessionStore::persist($session, [
        'subtotal' => $subtotal,
        'shipping_data' => ['country' => 'MY'],
    ]);

    return $session;
}

function applyCheckoutDiscounts(CheckoutSession $session): void
{
    (new ApplyDiscountsStep(
        vouchersAdapter: app(VouchersAdapter::class),
    ))->handle($session);
}

it('does not waive shipping from a snapshot condition without a committed voucher', function (): void {
    $session = checkoutSessionWithVouchers([]);
    $snapshot = $session->cart_snapshot ?? [];
    $snapshot['conditions'][] = [
        'name' => 'voucher_FREESHIP',
        'type' => 'voucher',
        'value' => '-100%',
        'attributes' => ['voucher_code' => 'FREESHIP', 'voucher_type' => 'free_shipping'],
    ];
    CheckoutSessionStore::persist($session, ['cart_snapshot' => $snapshot]);

    app(CalculateShippingStep::class)->handle($session);

    $session->refresh();
    expect($session->shipping_total)->toBe(800)
        ->and($session->shipping_data['free_shipping_voucher'] ?? false)->toBeFalse();
});

it('waives shipping through the ordered checkout path for a valid free shipping voucher', function (): void {
    Voucher::query()->create([
        'code' => 'ORDERED-FREESHIP',
        'name' => 'Ordered Free Shipping',
        'type' => 'free_shipping',
        'value' => 0,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $session = checkoutSessionWithVouchers(['ORDERED-FREESHIP']);

    applyCheckoutDiscounts($session);
    app(CalculateShippingStep::class)->handle($session);

    $session->refresh();
    expect($session->shipping_total)->toBe(0)
        ->and($session->shipping_data['free_shipping_voucher'] ?? false)->toBeTrue()
        ->and($session->discount_data['allocations'] ?? [])->toHaveCount(1);
});

it('does not waive shipping for an expired free shipping voucher', function (): void {
    Voucher::query()->create([
        'code' => 'EXPIRED-FREESHIP',
        'name' => 'Expired Free Shipping',
        'type' => 'free_shipping',
        'value' => 0,
        'currency' => 'USD',
        'status' => 'active',
        'starts_at' => now()->subDays(10),
        'expires_at' => now()->subDay(),
    ]);

    $session = checkoutSessionWithVouchers(['EXPIRED-FREESHIP']);

    applyCheckoutDiscounts($session);
    app(CalculateShippingStep::class)->handle($session);

    $session->refresh();
    expect($session->shipping_total)->toBe(800)
        ->and($session->discount_data['allocations'] ?? [])->toBeEmpty();
});

it('does not waive shipping for a free shipping voucher denied by stacking', function (): void {
    config()->set('checkout.integrations.vouchers.allow_multiple', true);
    config()->set('vouchers.stacking.rules', [['type' => 'max_vouchers', 'value' => 1]]);

    Voucher::query()->create([
        'code' => 'AA-FIXED-FIRST',
        'name' => 'Fixed First',
        'type' => 'fixed',
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    Voucher::query()->create([
        'code' => 'ZZ-FREESHIP-DENIED',
        'name' => 'Denied Free Shipping',
        'type' => 'free_shipping',
        'value' => 0,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $session = checkoutSessionWithVouchers(['AA-FIXED-FIRST', 'ZZ-FREESHIP-DENIED']);

    applyCheckoutDiscounts($session);
    app(CalculateShippingStep::class)->handle($session);

    $session->refresh();
    expect(array_column($session->discount_data['allocations'], 'code'))->toBe(['AA-FIXED-FIRST'])
        ->and($session->shipping_total)->toBe(800);
});

it('waives shipping for a zero subtotal free shipping voucher', function (): void {
    Voucher::query()->create([
        'code' => 'ZERO-SUBTOTAL-FREESHIP',
        'name' => 'Zero Subtotal Free Shipping',
        'type' => 'free_shipping',
        'value' => 0,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $session = checkoutSessionWithVouchers(['ZERO-SUBTOTAL-FREESHIP'], subtotal: 0);

    applyCheckoutDiscounts($session);
    app(CalculateShippingStep::class)->handle($session);

    $session->refresh();
    expect($session->shipping_total)->toBe(0)
        ->and($session->grand_total)->toBe(0);
});

it('waives shipping when a monetary cap is exhausted before the free shipping allocation', function (): void {
    config()->set('checkout.integrations.vouchers.allow_multiple', true);
    config()->set('vouchers.stacking.rules', [['type' => 'max_vouchers', 'value' => 2]]);

    Voucher::query()->create([
        'code' => 'AA-CAP-FIXED',
        'name' => 'Cap Fixed',
        'type' => 'fixed',
        'value' => 5000,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    Voucher::query()->create([
        'code' => 'ZZ-CAP-FREESHIP',
        'name' => 'Cap Free Shipping',
        'type' => 'free_shipping',
        'value' => 0,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $session = checkoutSessionWithVouchers(['AA-CAP-FIXED', 'ZZ-CAP-FREESHIP'], subtotal: 5000);

    applyCheckoutDiscounts($session);
    app(CalculateShippingStep::class)->handle($session);

    $session->refresh();
    expect($session->discount_total)->toBe(5000)
        ->and($session->shipping_total)->toBe(0)
        ->and(array_column($session->discount_data['allocations'], 'code'))->toContain('ZZ-CAP-FREESHIP');
});

it('feeds a direct cart free shipping voucher through the committed allocation path', function (): void {
    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();

    Cart::add('direct-free-ship-item', 'Direct Free Ship Item', 5000, 1);
    Cart::addShipping('Standard Shipping', 800, null, 'standard');

    Voucher::query()->create([
        'code' => 'DIRECT-FREESHIP',
        'name' => 'Direct Free Shipping',
        'type' => 'free_shipping',
        'value' => 0,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $liveCart = app('cart')->getCurrentCart();
    (new CartWithVouchers($liveCart))->applyVoucher('DIRECT-FREESHIP');

    $session = app(CheckoutServiceInterface::class)->startCheckout((string) Cart::getId());
    CheckoutSessionStore::persist($session, ['subtotal' => 5000, 'shipping_data' => ['country' => 'MY']]);

    applyCheckoutDiscounts($session);
    app(CalculateShippingStep::class)->handle($session);

    $session->refresh();
    expect($session->shipping_total)->toBe(0)
        ->and(array_column($session->discount_data['allocations'], 'code'))->toContain('DIRECT-FREESHIP');
});
