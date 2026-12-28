<?php

declare(strict_types=1);

use AIArmada\Checkout\Drivers\Payment\StripeWebhookHandler;
use AIArmada\Checkout\EntryPoints\Jobs\GenerateCheckoutDocumentsJob;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\States\PaymentFailed;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentStatus;
use AIArmada\CommerceSupport\Data\WebhookRequestData;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

it('maps terminal Stripe events before generic object status fields', function (string $eventType, array $object, PaymentStatus $expected): void {
    $handler = new StripeWebhookHandler;
    $request = new WebhookRequestData(json_encode([
        'id' => 'evt_test',
        'type' => $eventType,
        'created' => 1700000000,
        'data' => ['object' => $object],
    ], JSON_THROW_ON_ERROR));

    expect($handler->parseWebhook($request)->status)->toBe($expected);
})->with([
    'payment intent failed' => [
        'payment_intent.payment_failed',
        ['id' => 'pi_1', 'status' => 'requires_payment_method'],
        PaymentStatus::FAILED,
    ],
    'checkout async failed' => [
        'checkout.session.async_payment_failed',
        ['id' => 'cs_1', 'status' => 'complete', 'payment_status' => 'unpaid'],
        PaymentStatus::FAILED,
    ],
    'charge failed' => [
        'charge.failed',
        ['id' => 'ch_1', 'status' => 'failed'],
        PaymentStatus::FAILED,
    ],
    'charge refunded' => [
        'charge.refunded',
        ['id' => 'ch_2', 'status' => 'succeeded'],
        PaymentStatus::REFUNDED,
    ],
    'charge partially refunded' => [
        'charge.refunded',
        ['id' => 'ch_2p', 'status' => 'succeeded', 'amount' => 10000, 'amount_refunded' => 2500, 'refunded' => false],
        PaymentStatus::PARTIALLY_REFUNDED,
    ],
    'charge fully refunded' => [
        'charge.refunded',
        ['id' => 'ch_2f', 'status' => 'succeeded', 'amount' => 10000, 'amount_refunded' => 10000, 'refunded' => true],
        PaymentStatus::REFUNDED,
    ],
    'payment intent canceled' => [
        'payment_intent.canceled',
        ['id' => 'pi_2', 'status' => 'requires_payment_method'],
        PaymentStatus::CANCELLED,
    ],
    'checkout expired' => [
        'checkout.session.expired',
        ['id' => 'cs_2', 'status' => 'open'],
        PaymentStatus::CANCELLED,
    ],
    'checkout completed unpaid remains pending' => [
        'checkout.session.completed',
        ['id' => 'cs_3', 'status' => 'complete', 'payment_status' => 'unpaid'],
        PaymentStatus::PENDING,
    ],
    'payment intent succeeded' => [
        'payment_intent.succeeded',
        ['id' => 'pi_3', 'status' => 'succeeded'],
        PaymentStatus::PAID,
    ],
]);

it('returns unavailable when landing resolution is marked failed and docs are skipped', function (): void {
    config(['checkout.documents.generate_invoice' => true]);
    Bus::fake();
    $session = CheckoutSession::forceCreate([
        'cart_id' => 'checkout-docs-failed-session',
        'order_id' => (string) Str::uuid(),
        'status' => PaymentFailed::class,
    ]);

    (new GenerateCheckoutDocumentsJob(
        sessionId: $session->id,
        orderId: (string) $session->order_id,
        documentTypes: ['invoice'],
        ownerIsGlobal: true,
    ))->handle();

    Bus::assertNothingDispatched();
});
