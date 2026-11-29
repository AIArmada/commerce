<?php

declare(strict_types=1);

use AIArmada\Cart\Facades\Cart;
use AIArmada\Checkout\Exceptions\InvalidCheckoutStateException;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;

beforeEach(function (): void {
    config()->set('checkout.owner.enabled', true);
    config()->set('checkout.owner.include_global', false);
    config()->set('checkout.owner.auto_assign_on_create', true);
});

it('assigns the current owner when starting checkout', function (): void {
    $owner = User::factory()->create();

    Cart::setIdentifier('checkout-owner-assignment-test');
    Cart::add('checkout-owner-assignment-sku', 'Owner Scoped Item', 1500, 1);

    $session = OwnerContext::withOwner($owner, fn () => app(CheckoutServiceInterface::class)->startCheckout(Cart::getId()));

    expect($session->owner_type)->toBe($owner->getMorphClass())
        ->and((string) $session->owner_id)->toBe((string) $owner->getKey());
});

it('prevents resuming a checkout session from another owner context', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    Cart::setIdentifier('checkout-owner-isolation-test');
    Cart::add('checkout-owner-isolation-sku', 'Tenant Isolated Item', 2200, 1);

    $session = OwnerContext::withOwner($ownerA, fn () => app(CheckoutServiceInterface::class)->startCheckout(Cart::getId()));

    OwnerContext::withOwner($ownerB, function () use ($session): void {
        expect(fn () => app(CheckoutServiceInterface::class)->resumeCheckout($session->id))
            ->toThrow(InvalidCheckoutStateException::class);
    });
});

it('does not auto assign owner when auto assignment is disabled', function (): void {
    config()->set('checkout.owner.auto_assign_on_create', false);

    $owner = User::factory()->create();

    Cart::setIdentifier('checkout-owner-auto-assign-disabled-test');
    Cart::add('checkout-owner-auto-assign-disabled-sku', 'Owner Scoped Item', 1500, 1);

    $session = OwnerContext::withOwner($owner, fn () => app(CheckoutServiceInterface::class)->startCheckout(Cart::getId()));

    expect($session->owner_type)->toBeNull()
        ->and($session->owner_id)->toBeNull();
});

it('rejects mutation of another owners checkout even when the caller holds the model', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $session = OwnerContext::withOwner($ownerA, fn () => CheckoutSession::forceCreate([
        'cart_id' => 'cross-owner-checkout-mutation',
    ]));

    OwnerContext::withOwner($ownerB, function () use ($session): void {
        $service = app(CheckoutServiceInterface::class);

        expect(fn () => $service->processCheckout($session))->toThrow(InvalidCheckoutStateException::class)
            ->and(fn () => $service->retryPayment($session))->toThrow(InvalidCheckoutStateException::class)
            ->and(fn () => $service->cancelCheckout($session))->toThrow(InvalidCheckoutStateException::class)
            ->and(fn () => $service->handlePaymentCallback($session, 'failure'))->toThrow(InvalidCheckoutStateException::class);
    });
});
