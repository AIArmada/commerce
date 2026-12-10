<?php

declare(strict_types=1);

use AIArmada\Checkout\Actions\CheckoutFinalizer;
use AIArmada\Checkout\Actions\CheckoutService;
use AIArmada\Checkout\Actions\HandleCheckoutPaymentCallback;
use AIArmada\Checkout\Actions\PaymentAttemptManager;
use AIArmada\Checkout\Actions\SessionDataTransformerResolver;
use AIArmada\Checkout\Data\PaymentResult;
use AIArmada\Checkout\Data\PaymentStatus;
use AIArmada\Checkout\EntryPoints\Http\Controllers\PaymentCallbackController;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\Checkout\Runtime\PaymentGatewayResolverInterface;
use AIArmada\Checkout\Runtime\PaymentProcessorInterface;
use AIArmada\Checkout\Services\CheckoutStepRegistry;
use AIArmada\Checkout\Services\StepExecutor;
use AIArmada\Checkout\States\AwaitingPayment;
use AIArmada\Checkout\States\Completed;
use AIArmada\Checkout\Support\CheckoutCallbackTokenPolicy;
use AIArmada\Checkout\Support\CheckoutProcessGuard;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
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
    bindCheckoutCallbackTokenService('pay_single_use');

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'callback-token-single-use',
        'order_id' => $orderId,
        'payment_id' => 'pay_single_use',
        'grand_total' => 1000,
        'currency' => 'MYR',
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
        'payment_id' => 'pay_owned_callback',
        'grand_total' => 1000,
        'currency' => 'MYR',
        'status' => AwaitingPayment::class,
        'selected_payment_gateway' => 'chip',
        'payment_data' => [
            'callback_token' => 'owned-token',
            'callback_token_created_at' => CarbonImmutable::now()->toIso8601String(),
        ],
    ]));
    bindCheckoutCallbackTokenService('pay_owned_callback', $owner);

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

function bindCheckoutCallbackTokenService(string $paymentId, ?User $owner = null): void
{
    $processor = mock(PaymentProcessorInterface::class);
    $processor->shouldReceive('checkStatus')
        ->once()
        ->with($paymentId)
        ->andReturnUsing(function () use ($paymentId, $owner): PaymentResult {
            if ($owner !== null) {
                expect(OwnerContext::resolve()?->getKey())->toBe($owner->getKey());
            }

            return new PaymentResult(
                status: PaymentStatus::Completed,
                paymentId: $paymentId,
                amount: 1000,
                currency: 'MYR',
            );
        });

    $resolver = mock(PaymentGatewayResolverInterface::class);
    $resolver->shouldReceive('resolve')->with('chip')->once()->andReturn($processor);
    $registry = new CheckoutStepRegistry;
    $events = app(Dispatcher::class);

    app()->instance(CheckoutServiceInterface::class, new CheckoutService(
        stepRegistry: $registry,
        events: $events,
        stepExecutor: new StepExecutor($registry, $events),
        finalizer: new CheckoutFinalizer($events),
        paymentResolver: $resolver,
        attemptManager: app(PaymentAttemptManager::class),
        processGuard: app(CheckoutProcessGuard::class),
        transformerResolver: new SessionDataTransformerResolver,
        cartManager: null,
    ));
}

it('rejects relative and future callback token issuance timestamps', function (): void {
    config()->set('checkout.payment.callback_token_ttl', 3600);
    $policy = app(CheckoutCallbackTokenPolicy::class);
    $session = new CheckoutSession;

    foreach (['now', CarbonImmutable::now()->addHour()->toIso8601String(), '2026-02-30T00:00:00+00:00'] as $createdAt) {
        $session->payment_data = [
            'callback_token' => 'token',
            'callback_token_created_at' => $createdAt,
        ];

        expect($policy->isValid($session, 'token'))->toBeFalse();
    }

    $session->payment_data = [
        'callback_token' => 'token',
        'callback_token_created_at' => CarbonImmutable::now()->subMinute()->toIso8601String(),
    ];

    expect($policy->isValid($session, 'token'))->toBeTrue();

    config()->set('checkout.payment.callback_token_ttl', 0);

    expect($policy->isValid($session, 'token'))->toBeFalse();
});

it('rejects calendar-overflow issuance timestamps even within the token lifetime', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-02T00:10:00+00:00'));

    try {
        config()->set('checkout.payment.callback_token_ttl', 3600);
        $session = new CheckoutSession;
        $session->payment_data = [
            'callback_token' => 'token',
            'callback_token_created_at' => '2026-02-30T00:00:00+00:00',
        ];

        expect(app(CheckoutCallbackTokenPolicy::class)->isValid($session, 'token'))->toBeFalse();
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('rejects malformed checkout session identifiers without querying the database', function (): void {
    expect(app(HandleCheckoutPaymentCallback::class)->handle(
        sessionId: 'invalid-uuid',
        callbackType: 'success',
        callbackToken: 'forged',
    )->sessionNotFound)->toBeTrue();
});
