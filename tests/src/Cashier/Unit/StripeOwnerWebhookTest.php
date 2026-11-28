<?php

declare(strict_types=1);

use AIArmada\Cashier\Drivers\StripeGateway;
use AIArmada\Cashier\Events\WebhookHandled;
use AIArmada\Cashier\Events\WebhookReceived;
use AIArmada\Cashier\Exceptions\Webhook\WebhookVerificationException;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\OwnerScopedBillableUser;
use AIArmada\Commerce\Tests\Cashier\Fixtures\Tenant;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Laravel\Cashier\Http\Controllers\WebhookController;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Symfony\Component\HttpFoundation\HeaderBag;

uses(CashierTestCase::class);

function stripeOwnerSignature(string $payload, string $secret): string
{
    $timestamp = time();

    return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
}

function stripeOwnerGateway(): StripeGateway
{
    return new StripeGateway(['webhook_secret' => 'whsec_owner']);
}

beforeEach(function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);
    config()->set('cashier.secret', 'sk_test_owner');
});

it('allows a normal Stripe event whose customer belongs to the current owner', function (): void {
    $owner = Tenant::query()->create(['name' => 'Webhook owner']);

    OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Webhook customer',
        'email' => 'webhook-owner@example.com',
        'stripe_id' => 'cus_webhook_owner',
    ]));

    $raw = '{"id":"evt_owner","type":"payment_intent.succeeded","data":{"object":{"id":"pi_owner","customer":"cus_webhook_owner"}}}';
    $secret = 'whsec_owner';

    $controller = Mockery::mock(WebhookController::class);
    $controller->shouldReceive('handleWebhook')
        ->once()
        ->withArgs(fn (Request $request): bool => $request->getContent() === $raw)
        ->andReturn(['handled' => true]);
    $this->app->instance(WebhookController::class, $controller);

    Event::fake();

    $result = OwnerContext::withOwner($owner, fn () => stripeOwnerGateway()->handleWebhook(
        $raw,
        ['Stripe-Signature' => stripeOwnerSignature($raw, $secret)],
    ));

    expect($result)->toBe(['handled' => true]);
    Event::assertDispatched(WebhookReceived::class);
    Event::assertDispatched(WebhookHandled::class);
});

it('allows a customer event whose object id belongs to the current owner', function (): void {
    $owner = Tenant::query()->create(['name' => 'Customer event owner']);

    OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Customer event customer',
        'email' => 'customer-event@example.com',
        'stripe_id' => 'cus_customer_event',
    ]));

    $raw = '{"id":"evt_customer","type":"customer.updated","data":{"object":{"id":"cus_customer_event","object":"customer"}}}';
    $secret = 'whsec_owner';

    $controller = Mockery::mock(WebhookController::class);
    $controller->shouldReceive('handleWebhook')->once()->andReturn(['handled' => true]);
    $this->app->instance(WebhookController::class, $controller);

    Event::fake();

    $result = OwnerContext::withOwner($owner, fn () => stripeOwnerGateway()->handleWebhook(
        $raw,
        new HeaderBag(['Stripe-Signature' => [stripeOwnerSignature($raw, $secret)]]),
    ));

    expect($result)->toBe(['handled' => true]);
    Event::assertDispatched(WebhookReceived::class);
});

it('denies Stripe events without owner context before dispatching', function (): void {
    $raw = '{"id":"evt_missing_owner","type":"payment_intent.succeeded","data":{"object":{"id":"pi_missing","customer":"cus_missing"}}}';

    $controller = Mockery::mock(WebhookController::class);
    $controller->shouldNotReceive('handleWebhook');
    $this->app->instance(WebhookController::class, $controller);

    Event::fake();

    expect(fn () => stripeOwnerGateway()->handleWebhook(
        $raw,
        ['Stripe-Signature' => stripeOwnerSignature($raw, 'whsec_owner')],
    ))->toThrow(AuthorizationException::class);

    Event::assertNotDispatched(WebhookReceived::class);
    Event::assertNotDispatched(WebhookHandled::class);
});

it('denies Stripe events whose customer belongs to another owner', function (): void {
    $owner = Tenant::query()->create(['name' => 'Webhook foreign owner']);
    $other = Tenant::query()->create(['name' => 'Webhook other']);

    OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Foreign webhook customer',
        'email' => 'foreign-webhook@example.com',
        'stripe_id' => 'cus_foreign_webhook',
    ]));

    $raw = '{"id":"evt_foreign","type":"payment_intent.succeeded","data":{"object":{"id":"pi_foreign","customer":"cus_foreign_webhook"}}}';

    $controller = Mockery::mock(WebhookController::class);
    $controller->shouldNotReceive('handleWebhook');
    $this->app->instance(WebhookController::class, $controller);

    Event::fake();

    expect(fn () => OwnerContext::withOwner($other, fn () => stripeOwnerGateway()->handleWebhook(
        $raw,
        ['Stripe-Signature' => stripeOwnerSignature($raw, 'whsec_owner')],
    )))->toThrow(AuthorizationException::class);

    Event::assertNotDispatched(WebhookReceived::class);
});

it('denies Stripe events without a customer in owner mode', function (): void {
    $owner = Tenant::query()->create(['name' => 'No customer owner']);

    $raw = '{"id":"evt_no_customer","type":"invoice.paid","data":{"object":{"id":"in_no_customer"}}}';

    $controller = Mockery::mock(WebhookController::class);
    $controller->shouldNotReceive('handleWebhook');
    $this->app->instance(WebhookController::class, $controller);

    Event::fake();

    expect(fn () => OwnerContext::withOwner($owner, fn () => stripeOwnerGateway()->handleWebhook(
        $raw,
        ['Stripe-Signature' => stripeOwnerSignature($raw, 'whsec_owner')],
    )))->toThrow(AuthorizationException::class);

    Event::assertNotDispatched(WebhookReceived::class);
});

it('allows global Stripe events only in explicit global context', function (): void {
    $owner = Tenant::query()->create(['name' => 'Global webhook owner']);

    OwnerContext::withOwner(null, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Global webhook customer',
        'email' => 'global-webhook@example.com',
        'stripe_id' => 'cus_global_webhook',
    ]));

    $raw = '{"id":"evt_global","type":"payment_intent.succeeded","data":{"object":{"id":"pi_global","customer":"cus_global_webhook"}}}';

    $controller = Mockery::mock(WebhookController::class);
    $controller->shouldReceive('handleWebhook')->once()->andReturn(['handled' => true]);
    $this->app->instance(WebhookController::class, $controller);

    $global = OwnerContext::withOwner(null, fn () => stripeOwnerGateway()->handleWebhook(
        $raw,
        ['Stripe-Signature' => stripeOwnerSignature($raw, 'whsec_owner')],
    ));

    expect($global)->toBe(['handled' => true])
        ->and(fn () => OwnerContext::withOwner($owner, fn () => stripeOwnerGateway()->handleWebhook(
            $raw,
            ['Stripe-Signature' => stripeOwnerSignature($raw, 'whsec_owner')],
        )))->toThrow(AuthorizationException::class);
});

it('rejects signed Stripe payloads without a typed event before dispatching', function (): void {
    $raw = '{"id":"evt_untyped"}';

    $controller = Mockery::mock(WebhookController::class);
    $controller->shouldNotReceive('handleWebhook');
    $this->app->instance(WebhookController::class, $controller);

    Event::fake();

    expect(fn () => stripeOwnerGateway()->handleWebhook(
        $raw,
        ['Stripe-Signature' => stripeOwnerSignature($raw, 'whsec_owner')],
    ))->toThrow(WebhookVerificationException::class);

    Event::assertNotDispatched(WebhookReceived::class);
});

final class StripeOwnerReplayTransportClient implements ClientInterface
{
    /** @var array<string, mixed> */
    public function __construct(private readonly array $payload) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        if (! str_contains((string) $absUrl, '/v1/events/')) {
            return [(string) json_encode(['error' => ['message' => 'Unexpected endpoint']]), 400, []];
        }

        return [(string) json_encode($this->payload), 200, []];
    }
}

it('revalidates owner-bound Stripe events fetched for replay', function (): void {
    $owner = Tenant::query()->create(['name' => 'Replay owner']);

    OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Replay customer',
        'email' => 'replay-customer@example.com',
        'stripe_id' => 'cus_replay_owner',
    ]));

    $payload = [
        'id' => 'evt_replay',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => ['id' => 'pi_replay', 'customer' => 'cus_replay_owner']],
    ];

    $http = new StripeOwnerReplayTransportClient($payload);
    ApiRequestor::setHttpClient($http);

    $controller = Mockery::mock(WebhookController::class);
    $controller->shouldReceive('handleWebhook')->once()->andReturn(['handled' => true]);
    $this->app->instance(WebhookController::class, $controller);

    try {
        $result = OwnerContext::withOwner($owner, fn () => stripeOwnerGateway()->replayWebhookEvent('evt_replay'));

        expect($result)->toBe(['handled' => true]);
    } finally {
        ApiRequestor::setHttpClient(CurlClient::instance());
    }
});

it('rejects malformed Stripe events fetched for replay before dispatching', function (): void {
    $owner = Tenant::query()->create(['name' => 'Malformed replay owner']);

    $http = new StripeOwnerReplayTransportClient(['id' => 'evt_replay_malformed']);
    ApiRequestor::setHttpClient($http);

    $controller = Mockery::mock(WebhookController::class);
    $controller->shouldNotReceive('handleWebhook');
    $this->app->instance(WebhookController::class, $controller);

    Event::fake();

    try {
        expect(fn () => OwnerContext::withOwner($owner, fn () => stripeOwnerGateway()->replayWebhookEvent('evt_replay_malformed')))
            ->toThrow(WebhookVerificationException::class);

        Event::assertNotDispatched(WebhookReceived::class);
    } finally {
        ApiRequestor::setHttpClient(CurlClient::instance());
    }
});
