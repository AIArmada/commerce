<?php

declare(strict_types=1);

use AIArmada\Checkout\Actions\HandleCheckoutPaymentCallback;
use AIArmada\Checkout\Data\CheckoutResult;
use AIArmada\Checkout\EntryPoints\Http\Controllers\PaymentCallbackController;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\Checkout\States\AwaitingPayment;
use AIArmada\Checkout\States\Completed;
use AIArmada\Checkout\Support\CheckoutResultFactory;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

use function Pest\Laravel\mock;

it('rejects an expired callback token', function (): void {
    config()->set('checkout.payment.callback_token_ttl', 3600);
    config()->set('checkout.redirects.failure', '/checkout/failed');

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'callback-token-expired',
        'status' => AwaitingPayment::class,
        'selected_payment_gateway' => 'chip',
        'payment_data' => [
            'callback_token' => 'expired-token',
            'callback_token_created_at' => CarbonImmutable::now()->subHours(2)->toIso8601String(),
        ],
    ]);

    $response = app(PaymentCallbackController::class)->success(Request::create(
        '/checkout/payment/chip/success',
        'GET',
        [
            'session' => $session->getKey(),
            'checkout_callback_token' => 'expired-token',
        ],
    ));

    expect($response->getTargetUrl())->toContain('/checkout/failed')
        ->and($session->fresh()->status)->toBeInstanceOf(AwaitingPayment::class);
});

it('consumes a successful callback token without reprocessing a replay', function (): void {
    config()->set('checkout.redirects.success', '/orders/{order_id}');
    config()->set('checkout.redirects.failure', '/checkout/failed');

    $orderId = (string) Str::uuid();
    $checkoutService = mock(CheckoutServiceInterface::class);
    $checkoutService->shouldReceive('handlePaymentCallback')
        ->once()
        ->andReturnUsing(function (CheckoutSession $session) use ($orderId): CheckoutResult {
            CheckoutSessionStore::transitionStatus($session, Completed::class);
            CheckoutSessionStore::persist($session, [
                'order_id' => $orderId,
                'payment_redirect_url' => null,
            ]);

            return CheckoutResultFactory::success($session, $orderId);
        });
    app()->instance(CheckoutServiceInterface::class, $checkoutService);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'callback-token-single-use',
        'status' => AwaitingPayment::class,
        'selected_payment_gateway' => 'chip',
        'payment_data' => [
            'callback_token' => 'single-use-token',
            'callback_token_created_at' => CarbonImmutable::now()->toIso8601String(),
        ],
    ]);

    $request = static function () use ($session): Request {
        return Request::create(
            '/checkout/payment/chip/success',
            'GET',
            [
                'session' => $session->getKey(),
                'checkout_callback_token' => 'single-use-token',
            ],
        );
    };

    $controller = app(PaymentCallbackController::class);
    $firstResponse = $controller->success($request());
    $secondResponse = $controller->success($request());

    expect($firstResponse->getTargetUrl())->toContain('/orders/' . $orderId)
        ->and($secondResponse->getTargetUrl())->toContain('/orders/' . $orderId)
        ->and($session->fresh()->status)->toBeInstanceOf(Completed::class)
        ->and($session->fresh()->payment_data['callback_token_consumed_at'] ?? null)->toBeString();
});

it('rate-limits callback attempts per session before token processing', function (): void {
    config()->set('checkout.payment.callback_rate_limit.max_attempts', 1);
    config()->set('checkout.payment.callback_rate_limit.decay_seconds', 600);
    config()->set('checkout.redirects.failure', '/checkout/failed');

    $checkoutService = mock(CheckoutServiceInterface::class);
    $checkoutService->shouldReceive('handlePaymentCallback')->never();
    app()->instance(CheckoutServiceInterface::class, $checkoutService);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'callback-token-rate-limited',
        'status' => AwaitingPayment::class,
        'selected_payment_gateway' => 'chip',
        'payment_data' => [
            'callback_token' => 'rate-limit-token',
            'callback_token_created_at' => CarbonImmutable::now()->toIso8601String(),
        ],
    ]);

    $controller = app(PaymentCallbackController::class);
    $firstResponse = $controller->success(Request::create(
        '/checkout/payment/chip/success',
        'GET',
        [
            'session' => $session->getKey(),
            'checkout_callback_token' => 'wrong-token',
        ],
    ));
    $secondResponse = $controller->success(Request::create(
        '/checkout/payment/chip/success',
        'GET',
        [
            'session' => $session->getKey(),
            'checkout_callback_token' => 'rate-limit-token',
        ],
    ));

    expect($firstResponse->getTargetUrl())->toContain('/checkout/failed')
        ->and($secondResponse->getTargetUrl())->toContain('/checkout/failed')
        ->and($session->fresh()->status)->toBeInstanceOf(AwaitingPayment::class);
});

it('rejects a replaced browser callback token under the session lock', function (): void {
    $checkoutService = mock(CheckoutServiceInterface::class);
    $checkoutService->shouldReceive('handlePaymentCallback')->never();
    app()->instance(CheckoutServiceInterface::class, $checkoutService);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'replaced-browser-token',
        'status' => AwaitingPayment::class,
        'selected_payment_gateway' => 'chip',
        'payment_data' => [
            'callback_token' => 'replacement-token',
            'callback_token_created_at' => CarbonImmutable::now()->toIso8601String(),
        ],
    ]);

    $outcome = app(HandleCheckoutPaymentCallback::class)->handle(
        sessionId: (string) $session->getKey(),
        callbackType: 'failure',
        callbackToken: 'superseded-token',
    );

    expect($outcome->sessionNotFound)->toBeTrue()
        ->and($session->fresh()->status)->toBeInstanceOf(AwaitingPayment::class);
});

it('persists callback consumption in the verified session owner context', function (): void {
    config()->set('checkout.owner.enabled', true);
    config()->set('checkout.owner.include_global', false);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $session = OwnerContext::withOwner($owner, fn () => CheckoutSession::forceCreate([
        'cart_id' => 'owned-browser-callback',
        'status' => AwaitingPayment::class,
        'selected_payment_gateway' => 'chip',
        'payment_data' => [
            'callback_token' => 'owned-token',
            'callback_token_created_at' => CarbonImmutable::now()->toIso8601String(),
        ],
    ]));
    $checkoutService = mock(CheckoutServiceInterface::class);
    $checkoutService->shouldReceive('handlePaymentCallback')
        ->once()
        ->andReturnUsing(function (CheckoutSession $locked) use ($owner): CheckoutResult {
            expect(OwnerContext::resolve()?->getKey())->toBe($owner->getKey());
            CheckoutSessionStore::transitionStatus($locked, Completed::class);

            return CheckoutResultFactory::success($locked);
        });
    app()->instance(CheckoutServiceInterface::class, $checkoutService);

    OwnerContext::withOwner($other, function () use ($session, $other): void {
        $outcome = app(HandleCheckoutPaymentCallback::class)->handle(
            sessionId: (string) $session->getKey(),
            callbackType: 'success',
            expectedGateways: ['chip'],
            callbackToken: 'owned-token',
        );

        expect($outcome->result?->success)->toBeTrue()
            ->and(OwnerContext::resolve()?->getKey())->toBe($other->getKey());
    });

    OwnerContext::withOwner($owner, function () use ($session): void {
        expect($session->fresh()->payment_data['callback_token_consumed_at'] ?? null)->toBeString();
    });
});

it('loads the completed callback order in the verified owner context', function (): void {
    config()->set('checkout.owner.enabled', true);
    config()->set('checkout.owner.include_global', false);
    config()->set('orders.owner.enabled', true);
    config()->set('orders.owner.include_global', false);
    config()->set('checkout.response_mode', 'view');
    config()->set('checkout.views.enabled', true);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $order = OwnerContext::withOwner($owner, fn () => Order::factory()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]));
    $session = OwnerContext::withOwner($owner, fn () => CheckoutSession::forceCreate([
        'cart_id' => 'owned-callback-view',
        'order_id' => $order->getKey(),
        'status' => Completed::class,
        'selected_payment_gateway' => 'chip',
        'payment_data' => [
            'callback_token' => 'owned-view-token',
            'callback_token_created_at' => CarbonImmutable::now()->toIso8601String(),
        ],
    ]));

    OwnerContext::withOwner($other, function () use ($session, $order, $other): void {
        $response = app(PaymentCallbackController::class)->success(Request::create(
            '/checkout/payment/chip/success',
            'GET',
            [
                'session' => $session->getKey(),
                'checkout_callback_token' => 'owned-view-token',
            ],
        ));

        expect($response)->toBeInstanceOf(View::class)
            ->and($response->getData()['order']?->getKey())->toBe($order->getKey())
            ->and(OwnerContext::resolve()?->getKey())->toBe($other->getKey());
    });
});

it('rejects completed callbacks when the session owner no longer exists', function (): void {
    config()->set('checkout.owner.enabled', false);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'missing-owner-callback',
        'owner_type' => (new User)->getMorphClass(),
        'owner_id' => (string) Str::uuid(),
        'status' => Completed::class,
        'selected_payment_gateway' => 'chip',
        'payment_data' => [
            'callback_token' => 'missing-owner-token',
            'callback_token_created_at' => CarbonImmutable::now()->toIso8601String(),
        ],
    ]);

    config()->set('checkout.owner.enabled', true);

    $outcome = app(HandleCheckoutPaymentCallback::class)->handle(
        sessionId: (string) $session->getKey(),
        callbackType: 'success',
        expectedGateways: ['chip'],
        callbackToken: 'missing-owner-token',
    );

    expect($outcome->sessionNotFound)->toBeTrue();
});
