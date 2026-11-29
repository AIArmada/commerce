<?php

declare(strict_types=1);

use AIArmada\Checkout\Actions\HandleCheckoutPaymentCallback;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\Checkout\States\AwaitingPayment;

it('does not fail or compensate a session for an unsupported callback type', function (): void {
    $session = CheckoutSession::forceCreate([
        'cart_id' => 'unknown-callback',
        'status' => AwaitingPayment::class,
        'selected_payment_gateway' => 'chip',
    ]);

    $result = app(CheckoutServiceInterface::class)->handlePaymentCallback($session, 'unsupported');

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('Unknown callback type')
        ->and($session->fresh()->status)->toBeInstanceOf(AwaitingPayment::class)
        ->and($session->fresh()->getCompensationLog())->toBeEmpty();

    $outcome = app(HandleCheckoutPaymentCallback::class)->handle($session->id, 'unsupported');

    expect($outcome->sessionNotFound)->toBeTrue();
});
