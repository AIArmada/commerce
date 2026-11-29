<?php

declare(strict_types=1);

use AIArmada\Checkout\Http\Controllers\CheckoutWebhookController;
use AIArmada\Checkout\Webhooks\CheckoutSpatieSignatureValidator;
use AIArmada\Checkout\Webhooks\ProcessCheckoutWebhook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\WebhookClient\Models\WebhookCall;
use Spatie\WebhookClient\WebhookConfigRepository;

it('does not register checkout signature middleware on webhook route', function (): void {
    $route = Route::getRoutes()->getByName('checkout.webhook.chip');

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->not->toContain('AIArmada\\Checkout\\Http\\Middleware\\VerifyWebhookSignature');
});

it('validator allows webhook in non-production when checkout signature verification is disabled', function (): void {
    config()->set('checkout.webhooks.verify_signature', false);

    $validator = app(CheckoutSpatieSignatureValidator::class);
    $request = Request::create('/webhooks/chip', 'POST', [
        'reference' => 'chk_' . (string) Str::uuid(),
        'status' => 'paid',
        'event_type' => 'purchase.paid',
    ]);
    $config = app(WebhookConfigRepository::class)->getConfig('checkout.webhook.chip');

    expect($config)->not->toBeNull()
        ->and($validator->isValid($request, $config))->toBeTrue();
});

it('validator rejects webhook in production when checkout signature verification is disabled', function (): void {
    $originalEnv = app()->environment();
    app()->bind('env', fn () => 'production');

    config()->set('checkout.webhooks.verify_signature', false);

    $validator = app(CheckoutSpatieSignatureValidator::class);
    $request = Request::create('/webhooks/chip', 'POST', [
        'reference' => 'chk_' . (string) Str::uuid(),
        'status' => 'paid',
        'event_type' => 'purchase.paid',
    ]);
    $config = app(WebhookConfigRepository::class)->getConfig('checkout.webhook.chip');

    try {
        expect($config)->not->toBeNull()
            ->and($validator->isValid($request, $config))->toBeFalse();
    } finally {
        app()->bind('env', fn () => $originalEnv);
    }
});

it('rejects an unknown payload shape even when signature verification is disabled', function (): void {
    config()->set('checkout.webhooks.verify_signature', false);

    $validator = app(CheckoutSpatieSignatureValidator::class);
    $request = Request::create('/webhooks/chip', 'POST', ['unexpected' => 'shape']);
    $config = app(WebhookConfigRepository::class)->getConfig('checkout.webhook.chip');

    expect($config)->not->toBeNull()
        ->and($validator->isValid($request, $config))->toBeFalse();
});

it('uses the webhook route name instead of payload shape to select the gateway', function (): void {
    config()->set('checkout.webhooks.verify_signature', false);

    $validator = app(CheckoutSpatieSignatureValidator::class);
    $request = Request::create('/webhooks/stripe', 'POST', [
        'reference' => 'chk_' . (string) Str::uuid(),
        'status' => 'paid',
        'event_type' => 'purchase.paid',
    ]);
    $request->setRouteResolver(static fn () => Route::getRoutes()->getByName('checkout.webhook.stripe'));
    $config = app(WebhookConfigRepository::class)->getConfig('checkout.webhook.chip');

    expect($config)->not->toBeNull()
        ->and($validator->isValid($request, $config))->toBeFalse();
});

it('fails closed when the checkout-owned Stripe secret is missing', function (): void {
    config()->set('checkout.webhooks.verify_signature', true);
    config()->set('checkout.webhooks.stripe.secret', null);

    $validator = app(CheckoutSpatieSignatureValidator::class);
    $request = Request::create('/webhooks/stripe', 'POST', [
        'type' => 'checkout.session.completed',
        'data' => ['object' => []],
    ]);
    $config = app(WebhookConfigRepository::class)->getConfig('checkout.webhook.stripe');

    expect($config)->not->toBeNull()
        ->and($validator->isValid($request, $config))->toBeFalse();
});

it('ignores unsigned owner and event identity fields on signed checkout webhook replays', function (): void {
    Queue::fake();
    config()->set('checkout.webhooks.verify_signature', true);
    config()->set('checkout.webhooks.stripe.secret', 'checkout-signature-regression');
    $config = app(WebhookConfigRepository::class)->getConfig('checkout.webhook.stripe');
    $body = json_encode([
        'id' => 'evt_checkout_replay',
        'object' => 'event',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => ['id' => 'pi_checkout_replay', 'object' => 'payment_intent']],
    ], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, 'checkout-signature-regression');

    foreach (['attacker-1', 'attacker-2'] as $owner) {
        $request = Request::create(
            '/webhooks/stripe?__owner_type=team&__owner_id=' . $owner . '&event_id=' . $owner,
            'POST',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature],
            content: $body,
        );

        expect((new CheckoutWebhookController)($request, $config)->getStatusCode())->toBe(200);
    }

    $calls = WebhookCall::query()->where('name', 'checkout.webhook.stripe')->orderBy('id')->get();
    expect($calls)->toHaveCount(2);

    foreach ($calls as $call) {
        expect($call->payload)->toEqual(json_decode($body, true));
        (new ProcessCheckoutWebhook($call))->handle();
    }

    expect($calls[0]->fresh()?->status)->toBe('processed')
        ->and($calls[0]->fresh()?->getAttribute('event_id'))->toBe('evt_checkout_replay')
        ->and($calls[1]->fresh()?->status)->toBe('processed')
        ->and($calls[1]->fresh()?->getAttribute('event_id'))->toBeNull();
});
