<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active as AffiliateActive;
use AIArmada\Cart\Cart as BaseCart;
use AIArmada\Cart\Facades\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Checkout\Data\PaymentStatus;
use AIArmada\Checkout\Drivers\VouchersAdapter;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\Checkout\States\Processing;
use AIArmada\Checkout\Steps\ApplyDiscountsStep;
use AIArmada\Checkout\Steps\CreateOrderStep;
use AIArmada\Customers\Models\Customer;
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Contracts\OrderMetadataWriter;
use AIArmada\Orders\Contracts\OrderPaymentConfirmation;
use AIArmada\Orders\Contracts\OrderServiceInterface;
use AIArmada\Orders\Data\OrderIntakeData;
use AIArmada\Orders\Events\OrderPaid;
use AIArmada\Orders\Events\OrderProcessingStarted;
use AIArmada\Orders\Exceptions\OrderNotAwaitingPayment;
use AIArmada\Orders\Models\Order;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * @param  array<string, mixed>  $paymentData
 */
function createCheckoutAmountReconciliationSession(array $paymentData, int $grandTotal = 1000): CheckoutSession
{
    $session = CheckoutSession::forceCreate([
        'cart_id' => 'cart-amount-reconciliation-' . Str::random(8),
        'cart_snapshot' => ['items' => []],
        'payment_data' => array_merge([
            'type' => 'card',
            'status' => PaymentStatus::Completed->value,
            'transaction_id' => 'tx-amount-reconciliation',
            'gateway' => 'chip',
            'currency' => 'MYR',
        ], $paymentData),
        'selected_payment_gateway' => 'chip',
        'payment_id' => 'payment-amount-reconciliation',
        'subtotal' => $grandTotal,
        'grand_total' => $grandTotal,
        'currency' => 'MYR',
    ]);

    return CheckoutSessionStore::transitionStatus($session, Processing::class);
}

it('prefers the typed live cart bridge and never calls the snapshot builder path', function (): void {
    config()->set('checkout.create_order.confirm_payment', false);

    $customer = new Customer;
    $customer->forceFill(['id' => 'customer-live-cart']);

    $cart = new BaseCart(
        new InMemoryStorage,
        'typed-live-cart',
        events: null,
        eventsEnabled: false,
    );
    $cart->add('typed-live-item', 'Typed Live Item', 1250, 2, ['sku' => 'TYPED-LIVE-001']);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'typed-live-cart-id',
        'cart_snapshot' => [
            'items' => [
                ['name' => 'Snapshot Item', 'quantity' => 1, 'price' => 1],
            ],
        ],
        'billing_data' => ['line1' => 'Billing Street'],
        'shipping_data' => ['line1' => 'Shipping Street'],
        'payment_data' => [
            'type' => 'free_order',
            'affiliate_commission' => [
                'strategy' => 'registration_lines',
                'attribution_id' => (string) Str::uuid(),
            ],
        ],
        'subtotal' => 1,
        'grand_total' => 1,
        'currency' => 'MYR',
    ]);
    $session->setRelation('customer', $customer);
    CheckoutSessionStore::transitionStatus($session, Processing::class);

    $cartManager = mock(CartManagerInterface::class);
    $cartManager->shouldReceive('getById')
        ->once()
        ->with($session->cart_id)
        ->andReturn($cart);
    app()->instance(CartManagerInterface::class, $cartManager);

    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-TYPED-LIVE-CART',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createFromCart')
        ->once()
        ->withArgs(function (...$arguments) use ($customer, $session): bool {
            return ($arguments[0] ?? null) === $session->cart_id
                && ($arguments[1] ?? null) === $customer->getMorphClass()
                && ($arguments[2] ?? null) === (string) $customer->getKey()
                && ($arguments[3] ?? null) === ['line1' => 'Billing Street']
                && ($arguments[4] ?? null) === ['line1' => 'Shipping Street']
                && ($arguments[5] ?? null) === 'checkout'
                && ($arguments[6] ?? null) === $session->getKey()
                && ($arguments[7] ?? null) === $session->id;
        })
        ->andReturn(intakeSnapshotForCreateOrderStep($order));
    $metadataWriter->shouldReceive('merge')->once()->withArgs(fn (string $id, array $patch): bool => $id === (string) $order->getKey()
        && data_get($patch, 'checkout_session_id') === $session->id
        && data_get($patch, 'payment_data.affiliate_commission.strategy') === 'registration_lines')->andReturnNull();
    $orderService->shouldReceive('createOrder')->never();
    $fulfillment->shouldReceive('confirmFree')->once()->with((string) $order->getKey())->andReturnNull();
    app()->instance(OrderServiceInterface::class, $orderService);

    $result = app(CreateOrderStep::class)->handle($session);

    expect($result->isSuccessful())->toBeTrue()
        ->and($session->fresh()?->order_id)->toBe($order->id);
});

it('falls back to the snapshot builder only when the live cart is gone', function (): void {
    config()->set('checkout.create_order.confirm_payment', false);

    $customer = new Customer;
    $customer->forceFill(['id' => 'customer-missing-cart']);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'missing-live-cart-id',
        'cart_snapshot' => [
            'items' => [
                ['name' => 'Snapshot Item', 'quantity' => 1, 'price' => 900],
            ],
            'metadata' => [
                'network_attribution' => [
                    'link_code' => 'network-link-code',
                    'affiliate_id' => (string) Str::uuid(),
                    'offer_id' => (string) Str::uuid(),
                    'clicked_at' => now()->toIso8601String(),
                    'signature' => 'signed-cart-snapshot',
                ],
            ],
        ],
        'payment_data' => ['type' => 'free_order'],
        'subtotal' => 900,
        'grand_total' => 900,
        'currency' => 'MYR',
    ]);
    $session->setRelation('customer', $customer);
    CheckoutSessionStore::transitionStatus($session, Processing::class);

    $cartManager = mock(CartManagerInterface::class);
    $cartManager->shouldReceive('getById')
        ->once()
        ->with($session->cart_id)
        ->andReturnNull();
    app()->instance(CartManagerInterface::class, $cartManager);

    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-SNAPSHOT-FALLBACK',
    ]);

    $capturedOrderData = null;
    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);
    $fulfillment = mock(OrderFulfillment::class);
    $payments = mock(OrderPaymentConfirmation::class);
    app()->instance(OrderFulfillment::class, $fulfillment);
    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')
        ->once()
        ->andReturnUsing(function (array $orderData) use (&$capturedOrderData, $order): OrderIntakeData {
            $capturedOrderData = $orderData;

            return intakeSnapshotForCreateOrderStep($order);
        });
    $orderService->shouldReceive('createFromCart')->never();
    $fulfillment->shouldReceive('confirmFree')->once()->with((string) $order->getKey())->andReturnNull();
    app()->instance(OrderServiceInterface::class, $orderService);

    $result = app(CreateOrderStep::class)->handle($session);

    expect($result->isSuccessful())->toBeTrue()
        ->and(data_get($capturedOrderData, 'subtotal'))->toBe(900)
        ->and(data_get($capturedOrderData, 'grand_total'))->toBe(900)
        ->and(data_get($capturedOrderData, 'metadata.network_attribution.link_code'))->toBe('network-link-code')
        ->and(data_get($capturedOrderData, 'metadata.network_attribution.signature'))->toBe('signed-cart-snapshot')
        ->and($session->fresh()?->order_id)->toBe($order->id);
});

it('refreshes voucher-driven affiliate overrides before creating order metadata', function (): void {
    config()->set('cart.money.default_currency', 'MYR');
    config()->set('checkout.integrations.vouchers.enabled', true);
    config()->set('checkout.create_order.confirm_payment', false);

    Affiliate::create([
        'code' => 'AFFE2E3',
        'name' => 'Affiliate Three',
        'status' => AffiliateActive::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'MYR',
        'default_voucher_code' => 'AFFE2E3SAVE5',
    ]);

    Voucher::query()->create([
        'code' => 'AFFE2E3SAVE5',
        'name' => 'Affiliate Voucher',
        'type' => VoucherType::Fixed,
        'value' => 500,
        'currency' => 'MYR',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addDay(),
    ]);

    Cart::setInstance('public-checkout');
    Cart::setIdentifier('affiliate-voucher-override');
    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();
    Cart::add('sku-affiliate-voucher', 'Affiliate Voucher Product', 9700, 1, ['sku' => 'AFF-VOUCHER-001']);
    Cart::setMetadataBatch([
        'voucher_codes' => ['AFFE2E3SAVE5'],
        'promo_code' => 'AFFE2E3SAVE5',
    ]);

    $cartId = Cart::getId();

    expect($cartId)->not->toBeNull();

    $session = app(CheckoutServiceInterface::class)->startCheckout($cartId);

    expect(data_get($session->cart_snapshot, 'metadata.affiliate'))->toBeNull();

    CheckoutSessionStore::persist($session, [
        'subtotal' => 9700,
        'grand_total' => 9700,
        'currency' => 'MYR',
        'selected_payment_gateway' => 'chip',
        'payment_data' => ['type' => 'free_order'],
    ]);

    $cartManager = app(CartManagerInterface::class);
    $liveCart = $cartManager->getById($cartId);

    expect($liveCart)->not->toBeNull();

    $applyDiscountsStep = new ApplyDiscountsStep(vouchersAdapter: new VouchersAdapter, cartManager: $cartManager);
    $applyDiscountsResult = $applyDiscountsStep->handle($session);

    expect($applyDiscountsResult->isSuccessful())->toBeTrue();

    $session->refresh();

    $attribution = AffiliateAttribution::query()
        ->where('cart_identifier', Cart::getIdentifier())
        ->where('cart_instance', Cart::instance())
        ->latest('last_seen_at')
        ->first();

    expect($attribution)->not->toBeNull()
        ->and($attribution?->affiliate_code)->toBe('AFFE2E3')
        ->and($attribution?->voucher_code)->toBe('AFFE2E3SAVE5')
        ->and(data_get($session->cart_snapshot, 'metadata.affiliate'))->toBeNull()
        ->and(data_get($session->cart_snapshot, 'metadata.promo_code'))->toBe('AFFE2E3SAVE5')
        ->and($session->discount_total)->toBe(500)
        ->and($session->grand_total)->toBe(9200);

    $snapshotCartManager = mock(CartManagerInterface::class);
    $snapshotCartManager->shouldReceive('getById')
        ->once()
        ->with($session->cart_id)
        ->andReturnNull();
    app()->instance(CartManagerInterface::class, $snapshotCartManager);

    $capturedOrderData = null;

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')
        ->once()
        ->andReturnUsing(function (array $orderData) use (&$capturedOrderData): OrderIntakeData {
            $capturedOrderData = $orderData;

            $order = new Order;
            $order->id = (string) Str::uuid();
            $order->order_number = 'ORD-AFFILIATE-VOUCHER-OVERRIDE';

            return intakeSnapshotForCreateOrderStep($order);
        });
    $fulfillment->shouldReceive('confirmFree')->once()->andReturnNull();

    app()->instance(OrderServiceInterface::class, $orderService);

    $createOrderResult = app(CreateOrderStep::class)->handle($session);

    expect($createOrderResult->isSuccessful())->toBeTrue()
        ->and(data_get($capturedOrderData, 'metadata.affiliate_code'))->toBeNull()
        ->and(data_get($capturedOrderData, 'metadata.affiliate_id'))->toBeNull()
        ->and(data_get($capturedOrderData, 'metadata.voucher_codes.0'))->toBe('AFFE2E3SAVE5')
        ->and(data_get($capturedOrderData, 'metadata.promo_code'))->toBe('AFFE2E3SAVE5');
});

it('confirms payment when the reported amount exactly matches the checkout total', function (): void {
    config()->set('checkout.create_order.confirm_payment', true);

    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-AMOUNT-MATCH',
        'grand_total' => 1000,
        'currency' => 'MYR',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $payments->shouldReceive('confirmCheckout')
        ->once()
        ->withArgs(fn (...$arguments): bool => ($arguments[3] ?? null) === 1000)
        ->andReturnNull();
    app()->instance(OrderServiceInterface::class, $orderService);

    $session = createCheckoutAmountReconciliationSession(['amount' => 1000]);
    $result = app(CreateOrderStep::class)->handle($session);

    expect($result->isSuccessful())->toBeTrue()
        ->and($session->fresh()?->order_id)->toBe($order->id);
});

it('blocks payment confirmation when the reported amount mismatches the checkout total', function (): void {
    config()->set('checkout.create_order.confirm_payment', true);
    Event::fake([OrderPaid::class, OrderProcessingStarted::class]);
    Log::spy();

    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-AMOUNT-MISMATCH',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $payments->shouldReceive('confirmCheckout')->never();
    app()->instance(OrderServiceInterface::class, $orderService);

    $session = createCheckoutAmountReconciliationSession(['amount' => 999]);
    $result = app(CreateOrderStep::class)->handle($session);
    $freshSession = $session->fresh();

    expect($result->isSuccessful())->toBeFalse()
        ->and(data_get($freshSession?->payment_data, 'amount_reconciliation.status'))->toBe('mismatch')
        ->and(data_get($freshSession?->payment_data, 'amount_reconciliation.expected_amount'))->toBe(1000)
        ->and(data_get($freshSession?->payment_data, 'amount_reconciliation.received_amount'))->toBe(999)
        ->and($freshSession?->error_message)->toBe('Payment amount does not match the checkout total.');

    Event::assertNotDispatched(OrderPaid::class);
    Event::assertNotDispatched(OrderProcessingStarted::class);
    Log::shouldHaveReceived('warning')->once();
});

it('blocks payment confirmation when the reported currency mismatches the checkout currency', function (): void {
    config()->set('checkout.create_order.confirm_payment', true);
    Event::fake([OrderPaid::class, OrderProcessingStarted::class]);
    Log::spy();

    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-CURRENCY-MISMATCH',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $payments->shouldReceive('confirmCheckout')->never();
    app()->instance(OrderServiceInterface::class, $orderService);

    $session = createCheckoutAmountReconciliationSession([
        'amount' => 1000,
        'currency' => 'USD',
    ]);
    $result = app(CreateOrderStep::class)->handle($session);
    $freshSession = $session->fresh();

    expect($result->isSuccessful())->toBeFalse()
        ->and(data_get($freshSession?->payment_data, 'amount_reconciliation.status'))->toBe('mismatch')
        ->and(data_get($freshSession?->payment_data, 'amount_reconciliation.reason'))->toBe('currency_mismatch')
        ->and(data_get($freshSession?->payment_data, 'amount_reconciliation.expected_currency'))->toBe('MYR')
        ->and(data_get($freshSession?->payment_data, 'amount_reconciliation.received_currency'))->toBe('USD')
        ->and($freshSession?->error_message)->toBe('Payment currency does not match the checkout currency.');

    Event::assertNotDispatched(OrderPaid::class);
    Event::assertNotDispatched(OrderProcessingStarted::class);
    Log::shouldHaveReceived('warning')->once();
});

it('blocks payment confirmation when the payment currency is missing', function (): void {
    config()->set('checkout.create_order.confirm_payment', true);
    Event::fake([OrderPaid::class, OrderProcessingStarted::class]);

    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-CURRENCY-MISSING',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $payments->shouldReceive('confirmCheckout')->never();
    app()->instance(OrderServiceInterface::class, $orderService);

    $session = createCheckoutAmountReconciliationSession([
        'amount' => 1000,
        'currency' => null,
    ]);
    $result = app(CreateOrderStep::class)->handle($session);
    $freshSession = $session->fresh();

    expect($result->isSuccessful())->toBeFalse()
        ->and(data_get($freshSession?->payment_data, 'amount_reconciliation.reason'))->toBe('currency_mismatch')
        ->and(data_get($freshSession?->payment_data, 'amount_reconciliation.received_currency'))->toBeNull()
        ->and($freshSession?->error_message)->toBe('Payment currency does not match the checkout currency.');

    Event::assertNotDispatched(OrderPaid::class);
    Event::assertNotDispatched(OrderProcessingStarted::class);
});

it('fails closed when the payment amount is missing', function (): void {
    config()->set('checkout.create_order.confirm_payment', true);
    Event::fake([OrderPaid::class, OrderProcessingStarted::class]);

    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-AMOUNT-MISSING',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $payments->shouldReceive('confirmCheckout')->never();
    app()->instance(OrderServiceInterface::class, $orderService);

    $session = createCheckoutAmountReconciliationSession([]);
    $result = app(CreateOrderStep::class)->handle($session);
    $freshSession = $session->fresh();

    expect($result->isSuccessful())->toBeFalse()
        ->and(data_get($freshSession?->payment_data, 'amount_reconciliation.reason'))->toBe('amount_missing')
        ->and($freshSession?->error_message)->toBe('Payment amount does not match the checkout total.');

    Event::assertNotDispatched(OrderPaid::class);
    Event::assertNotDispatched(OrderProcessingStarted::class);
});

it('blocks payment confirmation when the order total drifted from the checkout total', function (): void {
    config()->set('checkout.create_order.confirm_payment', true);
    Log::spy();

    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-ORDER-TOTAL-DRIFT',
        'grand_total' => 1200,
        'currency' => 'MYR',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $payments->shouldReceive('confirmCheckout')->never();
    app()->instance(OrderServiceInterface::class, $orderService);

    $session = createCheckoutAmountReconciliationSession(['amount' => 1000]);
    $result = app(CreateOrderStep::class)->handle($session);
    $freshSession = $session->fresh();

    expect($result->isSuccessful())->toBeFalse()
        ->and(data_get($freshSession?->payment_data, 'order_reconciliation.status'))->toBe('mismatch')
        ->and(data_get($freshSession?->payment_data, 'order_reconciliation.reason'))->toBe('amount_mismatch')
        ->and(data_get($freshSession?->payment_data, 'order_reconciliation.session_grand_total'))->toBe(1000)
        ->and(data_get($freshSession?->payment_data, 'order_reconciliation.order_grand_total'))->toBe(1200)
        ->and($freshSession?->error_message)->toBe('The order total does not match the checkout total.');

    Log::shouldHaveReceived('warning')->once();
});

it('blocks payment confirmation when the order currency drifted from the checkout currency', function (): void {
    config()->set('checkout.create_order.confirm_payment', true);
    Log::spy();

    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-ORDER-CURRENCY-DRIFT',
        'grand_total' => 1000,
        'currency' => 'USD',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $payments->shouldReceive('confirmCheckout')->never();
    app()->instance(OrderServiceInterface::class, $orderService);

    $session = createCheckoutAmountReconciliationSession(['amount' => 1000]);
    $result = app(CreateOrderStep::class)->handle($session);
    $freshSession = $session->fresh();

    expect($result->isSuccessful())->toBeFalse()
        ->and(data_get($freshSession?->payment_data, 'order_reconciliation.status'))->toBe('mismatch')
        ->and(data_get($freshSession?->payment_data, 'order_reconciliation.reason'))->toBe('currency_mismatch')
        ->and(data_get($freshSession?->payment_data, 'order_reconciliation.session_currency'))->toBe('MYR')
        ->and(data_get($freshSession?->payment_data, 'order_reconciliation.order_currency'))->toBe('USD')
        ->and($freshSession?->error_message)->toBe('The order currency does not match the checkout currency.');

    Log::shouldHaveReceived('warning')->once();
});

it('blocks payment confirmation when the order carries no total', function (): void {
    config()->set('checkout.create_order.confirm_payment', true);
    Log::spy();

    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-ORDER-TOTAL-MISSING',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $payments->shouldReceive('confirmCheckout')->never();
    app()->instance(OrderServiceInterface::class, $orderService);

    $session = createCheckoutAmountReconciliationSession(['amount' => 1000]);
    $result = app(CreateOrderStep::class)->handle($session);
    $freshSession = $session->fresh();

    // The order model defaults grand_total to 0, so an order created
    // without totals fails closed as a total drift, never as a paid order.
    expect($result->isSuccessful())->toBeFalse()
        ->and(data_get($freshSession?->payment_data, 'order_reconciliation.reason'))->toBe('amount_mismatch')
        ->and(data_get($freshSession?->payment_data, 'order_reconciliation.order_grand_total'))->toBe(0)
        ->and($freshSession?->error_message)->toBe('The order total does not match the checkout total.');

    Log::shouldHaveReceived('warning')->once();
});

it('confirms free orders for processing without payment', function (): void {
    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-FREE-CONFIRM',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $fulfillment->shouldReceive('confirmFree')->once()->with((string) $order->getKey())->andReturnNull();
    $payments->shouldReceive('confirmCheckout')->never();
    app()->instance(OrderServiceInterface::class, $orderService);

    $cartManager = mock(CartManagerInterface::class);
    $cartManager->shouldReceive('getById')->andReturnNull();
    app()->instance(CartManagerInterface::class, $cartManager);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'cart-free-confirm',
        'cart_snapshot' => ['items' => []],
        'payment_data' => ['type' => 'free_order'],
        'subtotal' => 0,
        'grand_total' => 0,
        'currency' => 'MYR',
    ]);
    CheckoutSessionStore::transitionStatus($session, Processing::class);

    $result = app(CreateOrderStep::class)->handle($session);

    expect($result->isSuccessful())->toBeTrue();
});

it('fails the step when free order confirmation throws', function (): void {
    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-FREE-CONFIRM-FAIL',
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $fulfillment->shouldReceive('confirmFree')->once()->andThrow(new RuntimeException('boom'));
    app()->instance(OrderServiceInterface::class, $orderService);

    $cartManager = mock(CartManagerInterface::class);
    $cartManager->shouldReceive('getById')->andReturnNull();
    app()->instance(CartManagerInterface::class, $cartManager);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'cart-free-confirm-fail',
        'cart_snapshot' => ['items' => []],
        'payment_data' => ['type' => 'free_order'],
        'subtotal' => 0,
        'grand_total' => 0,
        'currency' => 'MYR',
    ]);
    CheckoutSessionStore::transitionStatus($session, Processing::class);

    $result = app(CreateOrderStep::class)->handle($session);

    expect($result->isSuccessful())->toBeFalse();
});

it('records a reconciliation mismatch when a session-marked free order owes a balance', function (): void {
    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-FREE-DIVERGED',
        'grand_total' => 1000,
        'paid_total' => 0,
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $fulfillment->shouldReceive('confirmFree')->once()->andThrow(
        new InvalidArgumentException('Only orders with no total can be confirmed as free orders.')
    );
    app()->instance(OrderServiceInterface::class, $orderService);

    $cartManager = mock(CartManagerInterface::class);
    $cartManager->shouldReceive('getById')->andReturnNull();
    app()->instance(CartManagerInterface::class, $cartManager);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'cart-free-diverged',
        'cart_snapshot' => ['items' => []],
        'payment_data' => ['type' => 'free_order'],
        'subtotal' => 0,
        'grand_total' => 0,
        'currency' => 'MYR',
    ]);
    CheckoutSessionStore::transitionStatus($session, Processing::class);

    $result = app(CreateOrderStep::class)->handle($session);

    $freshSession = $session->fresh();

    expect($result->isSuccessful())->toBeFalse()
        ->and(data_get($freshSession?->payment_data, 'free_order_reconciliation.status'))->toBe('mismatch')
        ->and(data_get($freshSession?->payment_data, 'free_order_reconciliation.reason'))->toBe('session_free_order_mismatch')
        ->and(data_get($freshSession?->payment_data, 'free_order_reconciliation.order_grand_total'))->toBe(1000)
        ->and($freshSession?->error_message)->toBe('The order total changed during checkout and payment is now required.');
});

it('classifies state rejections from the exception rather than its copy of the row', function (): void {
    $order = new Order;
    $order->forceFill([
        'id' => (string) Str::uuid(),
        'order_number' => 'ORD-FREE-STATE',
        // Deliberately stale-looking: classification must follow the
        // exception the seam threw, not this copy of the row.
        'grand_total' => 1000,
        'paid_total' => 0,
    ]);

    $orderService = mock(OrderServiceInterface::class);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->byDefault()->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    $fulfillment = mock(OrderFulfillment::class);

    $payments = mock(OrderPaymentConfirmation::class);

    app()->instance(OrderFulfillment::class, $fulfillment);

    app()->instance(OrderPaymentConfirmation::class, $payments);
    $orderService->shouldReceive('createOrder')->once()->andReturn(intakeSnapshotForCreateOrderStep($order));
    $fulfillment->shouldReceive('confirmFree')->once()->andThrow(
        OrderNotAwaitingPayment::forState('OnHold')
    );
    app()->instance(OrderServiceInterface::class, $orderService);

    $cartManager = mock(CartManagerInterface::class);
    $cartManager->shouldReceive('getById')->andReturnNull();
    app()->instance(CartManagerInterface::class, $cartManager);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'cart-free-state',
        'cart_snapshot' => ['items' => []],
        'payment_data' => ['type' => 'free_order'],
        'subtotal' => 0,
        'grand_total' => 0,
        'currency' => 'MYR',
    ]);
    CheckoutSessionStore::transitionStatus($session, Processing::class);

    $result = app(CreateOrderStep::class)->handle($session);

    $freshSession = $session->fresh();

    expect($result->isSuccessful())->toBeFalse()
        ->and(data_get($freshSession?->payment_data, 'free_order_reconciliation.reason'))->toBe('order_state_not_confirmable')
        ->and($freshSession?->error_message)->toBe('The order cannot be confirmed for processing in its current state.');
});

function intakeSnapshotForCreateOrderStep(Order $order): OrderIntakeData
{
    return new OrderIntakeData(
        id: (string) $order->getKey(),
        orderNumber: $order->order_number,
        grandTotal: (int) $order->grand_total,
        currency: $order->currency,
        paidTotal: $order->getTotalPaid(),
    );
}

it('does not propagate callback credentials or frozen provider requests to order metadata', function (): void {
    $session = new CheckoutSession;
    $session->selected_payment_gateway = 'mutable';
    $metadata = (new ReflectionMethod(CreateOrderStep::class, 'buildOrderMetadata'))->invoke(
        new CreateOrderStep,
        $session,
        [
            'gateway' => 'frozen',
            'callback_token' => 'secret',
            'callback_token_created_at' => 'timestamp',
            'payment_attempt' => ['request' => ['success_url' => 'secret-url']],
            'gateway_response' => ['secret' => 'provider-data'],
            'checkout_compensation_log' => [['data' => ['gateway_response' => ['secret' => 'nested']]]],
            'payment_failure_operation' => ['token' => 'secret-operation'],
            'obsolete_attempt_receipts' => [['secret' => 'receipt']],
            'affiliate_commission' => ['strategy' => 'registration_lines'],
        ],
    );

    expect($metadata['payment_gateway'])->toBe('frozen')
        ->and(array_keys($metadata['payment_data']))->toBe(['gateway', 'affiliate_commission'])
        ->and($metadata['payment_data']['affiliate_commission']['strategy'])->toBe('registration_lines');
});

it('creates orders with exact frozen line taxes and excludes shipping tax from item tax', function (): void {
    config()->set('checkout.create_order.confirm_payment', false);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'frozen-line-tax-order',
        'cart_snapshot' => ['items' => [
            ['id' => 'first', 'name' => 'First', 'quantity' => 1, 'price' => 1000],
            ['id' => 'second', 'name' => 'Second', 'quantity' => 1, 'price' => 1000],
        ]],
        'subtotal' => 2000,
        'shipping_total' => 200,
        'discount_total' => 100,
        'tax_total' => 72,
        'grand_total' => 2172,
        'tax_data' => [
            'lines' => [
                'first' => ['discount' => 50, 'additional_tax' => 60, 'included_tax' => 0],
                'second' => ['discount' => 50, 'additional_tax' => 0, 'included_tax' => 30],
            ],
            'shipping_additional_tax' => 12,
            'included_total' => 30,
        ],
        'payment_data' => ['status' => PaymentStatus::Completed->value],
    ]);

    $order = new Order;
    $order->forceFill(['id' => (string) Str::uuid(), 'order_number' => 'ORD-FROZEN-TAX']);
    $service = mock(OrderServiceInterface::class);
    $service->shouldReceive('createFromCart')->never();
    $service->shouldReceive('createOrder')->once()->andReturnUsing(function (array $orderData, array $items) use ($order): OrderIntakeData {
        expect(array_column($items, 'tax_amount'))->toBe([60, 0])
            ->and(array_column($items, 'discount_amount'))->toBe([50, 50])
            ->and($items[1]['metadata']['included_tax_minor'])->toBe(30)
            ->and($orderData['tax_total'])->toBe(72)
            ->and($orderData['grand_total'])->toBe(2172);

        return intakeSnapshotForCreateOrderStep($order);
    });
    app()->instance(OrderServiceInterface::class, $service);
    $metadataWriter = mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    expect(app(CreateOrderStep::class)->handle($session)->isSuccessful())->toBeTrue();
});
