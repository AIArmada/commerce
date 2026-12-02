<?php

declare(strict_types=1);

use AIArmada\Checkout\Contracts\CheckoutSessionLookup;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('reads checkout recovery and discount allocations only for the exact owner and order', function (): void {
    config()->set('checkout.owner.enabled', false);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $cartId = (string) Str::uuid();
    $orderId = (string) Str::uuid();
    $session = CheckoutSession::forceCreate([
        'cart_id' => $cartId,
        'order_id' => $orderId,
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
        'billing_data' => ['email' => 'owner@example.com'],
        'discount_data' => ['allocations' => [['requested_amount' => 100]]],
    ]);
    CheckoutSession::forceCreate([
        'cart_id' => $cartId,
        'owner_type' => $other->getMorphClass(),
        'owner_id' => $other->getKey(),
        'billing_data' => ['email' => 'other@example.com'],
    ]);

    $reader = app(CheckoutSessionLookup::class);

    expect($reader->latestForCart($cartId, $owner->getMorphClass(), $owner->getKey())?->purchaserEmail)->toBe('owner@example.com')
        ->and($reader->latestForCart($cartId, null, null))->toBeNull()
        ->and($reader->latestForCart($cartId, $owner->getMorphClass(), null))->toBeNull()
        ->and($reader->allocationsForOrder($session->id, $orderId, $owner->getMorphClass(), $owner->getKey()))->toBe([['requested_amount' => 100]])
        ->and($reader->allocationsForOrder($session->id, $orderId, $other->getMorphClass(), $other->getKey()))->toBeNull()
        ->and($reader->allocationsForOrder($session->id, (string) Str::uuid(), $owner->getMorphClass(), $owner->getKey()))->toBeNull();
});

it('rejects malformed session and order identifiers without executing checkout recovery queries', function (): void {
    $reader = app(CheckoutSessionLookup::class);
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        expect($reader->allocationsForOrder('invalid', (string) Str::uuid(), null, null))->toBeNull()
            ->and($reader->allocationsForOrder((string) Str::uuid(), 'invalid', null, null))->toBeNull()
            ->and(DB::getQueryLog())->toBe([]);
    } finally {
        DB::disableQueryLog();
    }
});
