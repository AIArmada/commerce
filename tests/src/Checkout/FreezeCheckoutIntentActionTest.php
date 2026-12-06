<?php

declare(strict_types=1);

use AIArmada\Checkout\Actions\FreezeCheckoutIntentAction;
use AIArmada\Checkout\Data\CheckoutIntentData;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\States\Pending;
use Illuminate\Support\Str;

it('freezes checkout intent once and rejects a changed replay', function (): void {
    config()->set('checkout.owner.enabled', false);

    $session = CheckoutSession::forceCreate([
        'cart_id' => (string) Str::uuid(),
        'status' => Pending::class,
        'currency' => 'MYR',
    ]);
    $actor = (string) Str::uuid();
    $data = new CheckoutIntentData('user', $actor, 'MYR', ['name' => 'Buyer', 'email' => 'buyer@example.com'], 'chip', ['event_checkout' => ['event_id' => 'event', 'quantity' => 2]]);
    $action = app(FreezeCheckoutIntentAction::class);
    $action->handle($session, $data);
    $action->handle($session, new CheckoutIntentData('user', $actor, 'MYR', ['email' => 'buyer@example.com', 'name' => 'Buyer'], 'chip', ['event_checkout' => ['quantity' => 2, 'event_id' => 'event']]));

    expect(fn () => $action->handle($session, new CheckoutIntentData('user', $actor, 'MYR', $data->billing, 'other', $data->context)))
        ->toThrow(RuntimeException::class)
        ->and(fn () => $action->handle($session, new CheckoutIntentData('user', $actor, 'MYR', $data->billing, 'chip', ['event_checkout' => ['event_id' => 'event', 'quantity' => 3]])))
        ->toThrow(RuntimeException::class)
        ->and($session->refresh()->selected_payment_gateway)->toBe('chip')
        ->and($session->payment_data['event_checkout']['quantity'])->toBe(2);
});
