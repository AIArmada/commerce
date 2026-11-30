<?php

declare(strict_types=1);

use AIArmada\Checkout\EntryPoints\Http\Controllers\CheckoutWebhookController;
use AIArmada\Checkout\EntryPoints\Webhooks\CheckoutSpatieSignatureValidator;
use AIArmada\Checkout\EntryPoints\Webhooks\ProcessCheckoutWebhook;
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

it('rejects unsigned query parameters on a correctly signed Stripe webhook', function (): void {
    config()->set('checkout.webhooks.verify_signature', true);
    config()->set('checkout.webhooks.stripe.secret', 'checkout-test-signing-secret');

    $payload = json_encode([
        'id' => 'evt_checkout_signed',
        'type' => 'checkout.session.completed',
        'data' => ['object' => ['payment_status' => 'unpaid', 'client_reference_id' => 'chk_' . Str::uuid()]],
    ], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $payload, 'checkout-test-signing-secret');
    $headers = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
    ];

    $validator = app(CheckoutSpatieSignatureValidator::class);
    $config = app(WebhookConfigRepository::class)->getConfig('checkout.webhook.stripe');

    $signed = Request::create('/webhooks/stripe', 'POST', [], [], [], $headers, $payload);
    $injected = Request::create('/webhooks/stripe?status=paid', 'POST', [], [], [], $headers, $payload);

    expect($validator->isValid($signed, $config))->toBeTrue()
        ->and($validator->isValid($injected, $config))->toBeFalse();
});

it('rejects signed Stripe webhooks without a checkout session reference', function (): void {
    config()->set('checkout.webhooks.verify_signature', true);
    config()->set('checkout.webhooks.stripe.secret', 'checkout-test-signing-secret');

    $payload = json_encode([
        'id' => 'evt_unrelated',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => ['id' => 'pi_unrelated', 'status' => 'succeeded']],
    ], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $payload, 'checkout-test-signing-secret');
    $request = Request::create('/webhooks/stripe', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
    ], content: $payload);

    $config = app(WebhookConfigRepository::class)->getConfig('checkout.webhook.stripe');

    expect(app(CheckoutSpatieSignatureValidator::class)->isValid($request, $config))->toBeFalse();
});

it('rejects query-only webhook references even when signature verification is disabled', function (): void {
    config()->set('checkout.webhooks.verify_signature', false);

    $validator = app(CheckoutSpatieSignatureValidator::class);
    $config = app(WebhookConfigRepository::class)->getConfig('checkout.webhook.chip');
    $request = Request::create('/webhooks/chip?reference=chk_' . Str::uuid() . '&status=paid', 'POST');

    expect($validator->isValid($request, $config))->toBeFalse();
});

it('deduplicates signed checkout replays and ignores provider-supplied owner metadata', function (): void {
    Queue::fake();
    config()->set('checkout.webhooks.verify_signature', true);
    config()->set('checkout.webhooks.stripe.secret', 'checkout-signature-regression');
    $config = app(WebhookConfigRepository::class)->getConfig('checkout.webhook.stripe');
    $payload = [
        'id' => 'evt_checkout_replay',
        'object' => 'event',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => ['id' => 'pi_checkout_replay', 'object' => 'payment_intent', 'metadata' => ['checkout_session_id' => 'chk_' . Str::uuid()]]],
    ];
    $timestamp = time();

    foreach (['attacker-1', 'attacker-2'] as $owner) {
        $body = json_encode(array_merge($payload, [
            '__owner_type' => 'team',
            '__owner_id' => $owner,
        ]), JSON_THROW_ON_ERROR);
        $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, 'checkout-signature-regression');
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature];

        $injected = Request::create('/webhooks/stripe?__owner_type=team&__owner_id=' . $owner . '&event_id=' . $owner, 'POST', server: $headers, content: $body);
        expect(app(CheckoutSpatieSignatureValidator::class)->isValid($injected, $config))->toBeFalse();

        $request = Request::create('/webhooks/stripe', 'POST', server: $headers, content: $body);
        $request->setRouteResolver(static fn () => Route::getRoutes()->getByName('checkout.webhook.stripe'));
        expect((new CheckoutWebhookController)($request)->getStatusCode())->toBe(200);
    }

    $calls = WebhookCall::query()->where('name', 'checkout.webhook.stripe')->orderBy('id')->get();
    expect($calls)->toHaveCount(2);

    foreach ($calls as $call) {
        expect($call->payload)->toEqual($payload);
        (new ProcessCheckoutWebhook($call))->handle();
    }

    expect($calls[0]->fresh()?->status)->toBe('processed')
        ->and($calls[0]->fresh()?->getAttribute('event_id'))->toBe('evt_checkout_replay')
        ->and($calls[0]->fresh()?->getAttribute('owner_id'))->toBeNull()
        ->and($calls[1]->fresh()?->status)->toBe('processed')
        ->and($calls[1]->fresh()?->getAttribute('event_id'))->toBeNull();
});
