<?php

declare(strict_types=1);

use AIArmada\Cashier\Events\WebhookHandled;
use AIArmada\Cashier\Events\WebhookReceived;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use Illuminate\Http\Request;

uses(CashierTestCase::class);

it('preserves the handled webhook gateway and payload', function (): void {
    $payload = ['type' => 'invoice.paid', 'data' => ['id' => 'inv_xxx']];
    $event = new WebhookHandled('stripe', $payload);

    expect($event->gateway())->toBe('stripe')
        ->and($event->payload())->toBe($payload);
});

it('preserves the received webhook gateway, payload and optional request', function (): void {
    $request = Request::create('/webhook', 'POST');
    $payload = ['event' => 'purchase.paid'];
    $event = new WebhookReceived('chip', $payload, $request);

    expect($event->request)->toBe($request)
        ->and($event->gateway())->toBe('chip')
        ->and($event->payload())->toBe($payload)
        ->and($event->eventType())->toBe('purchase.paid');

    $stripePayload = ['type' => 'subscription.created', 'id' => 'sub_xxx'];
    $stripe = new WebhookReceived('stripe', $stripePayload);

    expect($stripe->gateway())->toBe('stripe')
        ->and($stripe->payload())->toBe($stripePayload)
        ->and($stripe->request)->toBeNull()
        ->and($stripe->eventType())->toBe('subscription.created');
});

it('returns null when no event type is present in the received webhook', function (): void {
    $event = new WebhookReceived('stripe', ['id' => 'evt_xxx', 'data' => []]);

    expect($event->eventType())->toBeNull();
});
