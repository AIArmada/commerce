<?php

declare(strict_types=1);

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\States\Completed;
use AIArmada\Checkout\States\PaymentFailed;
use AIArmada\Checkout\States\Processing;

describe('State transitions', function (): void {
    it('synchronizes authoritative state without merging a stale cached cast', function (): void {
        $session = new CheckoutSession;
        $session->setRawAttributes(['status' => 'processing']);
        expect($session->status)->toBeInstanceOf(Processing::class);

        $locked = new CheckoutSession;
        $locked->setRawAttributes(['status' => 'completed', 'payment_id' => 'pay_winner']);

        CheckoutSessionStore::syncFromLocked($session, $locked);

        expect($session->status)->toBeInstanceOf(Completed::class)
            ->and($session->getRawOriginal('status'))->toBe('completed')
            ->and($session->payment_id)->toBe('pay_winner')
            ->and($session->isDirty())->toBeFalse();
    });

    it('allows processing to payment failed transition', function (): void {
        $session = new CheckoutSession;
        $session->status = new Processing($session);

        expect($session->status->canTransitionTo(PaymentFailed::class))->toBeTrue();
    });

    it('allows processing to completed transition', function (): void {
        $session = new CheckoutSession;
        $session->status = new Processing($session);

        expect($session->status->canTransitionTo(Completed::class))->toBeTrue();
    });
});
