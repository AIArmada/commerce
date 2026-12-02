<?php

declare(strict_types=1);

use AIArmada\Checkout\Actions\ProcessCheckoutPaymentNotification;
use AIArmada\Checkout\EntryPoints\Webhooks\ProcessCheckoutWebhook;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\Checkout\States\AwaitingPayment;
use AIArmada\Checkout\States\Cancelled;
use AIArmada\Checkout\States\Completed;
use AIArmada\Checkout\States\PaymentFailed;
use AIArmada\Checkout\States\PaymentProcessing;
use AIArmada\Checkout\States\Pending;
use AIArmada\Checkout\States\Processing;
use AIArmada\Checkout\Support\CheckoutPaymentReference;
use AIArmada\Checkout\Support\CheckoutResultFactory;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\WebhookClient\Models\WebhookCall;

use function Pest\Laravel\mock;

describe('ProcessCheckoutPaymentNotification', function (): void {
    it('is idempotent for already completed sessions', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-completed',
            'status' => Completed::class,
            'completed_at' => now(),
            'selected_payment_gateway' => 'chip',
        ]);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')->never();
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['reference' => CheckoutPaymentReference::forSession($session)],
            callbackType: 'success',
            expectedGateways: ['chip'],
        );
    });

    it('skips sessions using a different payment gateway', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-gateway-filter',
            'status' => AwaitingPayment::class,
            'selected_payment_gateway' => 'cashier',
        ]);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')->never();
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['reference' => CheckoutPaymentReference::forSession($session)],
            callbackType: 'success',
            expectedGateways: ['chip', 'cashier-chip'],
        );
    });

    it('processes success callbacks for sessions in awaiting payment state', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-awaiting-success',
            'status' => AwaitingPayment::class,
            'selected_payment_gateway' => 'chip',
        ]);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')
            ->once()
            ->withArgs(fn (CheckoutSession $s, string $type): bool => $s->id === $session->id && $type === 'success')
            ->andReturn(CheckoutResultFactory::success($session));
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['reference' => CheckoutPaymentReference::forSession($session)],
            callbackType: 'success',
            expectedGateways: ['chip'],
        );
    });

    it('skips success callbacks for sessions in pending state', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-pending-skip-success',
            'status' => Pending::class,
            'selected_payment_gateway' => 'chip',
        ]);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')->never();
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['reference' => CheckoutPaymentReference::forSession($session)],
            callbackType: 'success',
            expectedGateways: ['chip'],
        );
    });

    it('processes failure callbacks for sessions in pending state', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-pending-failure',
            'status' => Pending::class,
            'selected_payment_gateway' => 'chip',
        ]);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')
            ->once()
            ->withArgs(fn (CheckoutSession $s, string $type): bool => $s->id === $session->id && $type === 'failure')
            ->andReturn(CheckoutResultFactory::failed($session, 'Payment failed'));
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['reference' => CheckoutPaymentReference::forSession($session)],
            callbackType: 'failure',
            expectedGateways: ['chip'],
        );
    });

    it('processes cancel callbacks for sessions in pending state', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-pending-cancel',
            'status' => Pending::class,
            'selected_payment_gateway' => 'chip',
        ]);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')
            ->once()
            ->withArgs(fn (CheckoutSession $s, string $type): bool => $s->id === $session->id && $type === 'cancel')
            ->andReturn(CheckoutResultFactory::failed($session, 'Payment cancelled'));
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['reference' => CheckoutPaymentReference::forSession($session)],
            callbackType: 'cancel',
            expectedGateways: ['chip'],
        );
    });

    it('rejects conflicting checkout session references', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-conflicting-ref',
            'status' => AwaitingPayment::class,
            'selected_payment_gateway' => 'chip',
        ]);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')->never();
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        app(ProcessCheckoutPaymentNotification::class)->handle(
            payload: [
                'reference' => CheckoutPaymentReference::forSession($session),
                'metadata' => ['checkout_session_id' => 'chk_' . (string) Str::uuid()],
            ],
            callbackType: 'success',
            expectedGateways: ['chip'],
        );
    });

    it('silently returns when the session reference is missing', function (): void {
        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')->never();
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['status' => 'paid'],
            callbackType: 'success',
            expectedGateways: ['chip'],
        );
    });

    it('silently returns when the session does not exist in the database', function (): void {
        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')->never();
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['reference' => 'chk_' . (string) Str::uuid()],
            callbackType: 'success',
            expectedGateways: ['chip'],
        );
    });

    it('processes through sessions in payment processing state', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-payment-processing',
            'selected_payment_gateway' => 'chip',
        ]);
        CheckoutSessionStore::transitionStatus($session, Processing::class);
        $session = $session->fresh();
        CheckoutSessionStore::transitionStatus($session, PaymentProcessing::class);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')
            ->once()
            ->withArgs(fn (CheckoutSession $s, string $type): bool => $s->id === $session->id && $type === 'success')
            ->andReturn(CheckoutResultFactory::success($session));
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['reference' => CheckoutPaymentReference::forSession($session)],
            callbackType: 'success',
            expectedGateways: ['chip'],
        );
    });

    it('skips callbacks for sessions in cancelled state', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-cancelled',
            'status' => Pending::class,
            'selected_payment_gateway' => 'chip',
        ]);
        CheckoutSessionStore::transitionStatus($session, Cancelled::class);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')->never();
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['reference' => CheckoutPaymentReference::forSession($session)],
            callbackType: 'success',
            expectedGateways: ['chip'],
        );
    });

    it('processes success callbacks for sessions in payment failed state', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-payment-failed-process',
            'status' => Pending::class,
            'selected_payment_gateway' => 'chip',
        ]);
        CheckoutSessionStore::transitionStatus($session, PaymentFailed::class);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')
            ->once()
            ->withArgs(fn (CheckoutSession $s, string $type): bool => $s->id === $session->id && $type === 'success')
            ->andReturn(CheckoutResultFactory::success($session));
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['reference' => CheckoutPaymentReference::forSession($session)],
            callbackType: 'success',
            expectedGateways: ['chip'],
        );
    });

    it('resolves session reference from metadata.checkout_session_id', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'test-notification-metadata-ref',
            'status' => AwaitingPayment::class,
            'selected_payment_gateway' => 'cashier',
        ]);

        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')
            ->once()
            ->withArgs(fn (CheckoutSession $s): bool => $s->id === $session->id)
            ->andReturn(CheckoutResultFactory::success($session));
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        $action = app(ProcessCheckoutPaymentNotification::class);
        $action->handle(
            payload: ['metadata' => ['checkout_session_id' => CheckoutPaymentReference::forSession($session)]],
            callbackType: 'success',
            expectedGateways: ['cashier'],
        );
    });
});

it('stamps and deduplicates Stripe webhook deliveries by their actual event type', function (): void {
    Schema::dropIfExists('webhook_calls');
    (require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/1970_01_01_000004_create_webhook_calls_table.php.stub')->up();

    config()->set('checkout.routes.webhooks.stripe', [
        'config' => 'checkout-stripe-type-test',
        'gateways' => ['cashier'],
    ]);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'stripe-webhook-event-type',
        'status' => AwaitingPayment::class,
        'selected_payment_gateway' => 'cashier',
    ]);

    $service = mock(CheckoutServiceInterface::class);
    $service->shouldReceive('handlePaymentCallback')
        ->twice()
        ->andReturn(CheckoutResultFactory::success($session));

    $payload = [
        'id' => 'evt_checkout_stripe_type',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => [
            'id' => 'pi_checkout_stripe_type',
            'status' => 'succeeded',
            'metadata' => ['checkout_session_id' => CheckoutPaymentReference::forSession($session)],
        ]],
    ];

    $attributes = [
        'name' => 'checkout-stripe-type-test',
        'url' => 'https://example.test/webhooks/stripe',
        'headers' => [],
        'payload' => $payload,
    ];

    $first = WebhookCall::query()->create($attributes);
    $duplicate = WebhookCall::query()->create($attributes);
    $distinct = WebhookCall::query()->create(array_replace($attributes, [
        'payload' => array_replace($payload, ['type' => 'checkout.session.completed']),
    ]));

    (new ProcessCheckoutWebhook($first))->handle();
    (new ProcessCheckoutWebhook($duplicate))->handle();
    (new ProcessCheckoutWebhook($distinct))->handle();

    expect($first->fresh()->getAttribute('event_type'))->toBe('payment_intent.succeeded')
        ->and($first->fresh()->getAttribute('event_id'))->toBe($payload['id'])
        ->and($duplicate->fresh()->getAttribute('processed_at'))->not->toBeNull()
        ->and($duplicate->fresh()->getAttribute('event_id'))->toBeNull()
        ->and($distinct->fresh()->getAttribute('event_type'))->toBe('checkout.session.completed')
        ->and($distinct->fresh()->getAttribute('event_id'))->toBe($payload['id']);
});
