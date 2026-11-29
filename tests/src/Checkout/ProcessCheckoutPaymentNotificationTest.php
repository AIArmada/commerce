<?php

declare(strict_types=1);

use AIArmada\Checkout\Actions\ProcessCheckoutPaymentNotification;
use AIArmada\Checkout\Contracts\CheckoutServiceInterface;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\States\AwaitingPayment;
use AIArmada\Checkout\States\Cancelled;
use AIArmada\Checkout\States\Completed;
use AIArmada\Checkout\States\PaymentFailed;
use AIArmada\Checkout\States\PaymentProcessing;
use AIArmada\Checkout\States\Pending;
use AIArmada\Checkout\States\Processing;
use AIArmada\Checkout\Support\CheckoutPaymentReference;
use AIArmada\Checkout\Support\CheckoutResultFactory;
use Illuminate\Support\Str;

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
