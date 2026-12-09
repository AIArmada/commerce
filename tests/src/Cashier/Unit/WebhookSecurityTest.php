<?php

declare(strict_types=1);

use AIArmada\Cashier\Actions\ReplayWebhook;
use AIArmada\Cashier\Actions\SyncWebhook;
use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Contracts\WebhookEventSource;
use AIArmada\Cashier\Drivers\ChipGateway;
use AIArmada\Cashier\Drivers\StripeGateway;
use AIArmada\Cashier\Events\WebhookHandled;
use AIArmada\Cashier\Events\WebhookReceived;
use AIArmada\Cashier\Exceptions\GatewayRetrievalException;
use AIArmada\Cashier\Exceptions\Webhook\WebhookVerificationException;
use AIArmada\Cashier\Facades\Cashier;
use AIArmada\Cashier\GatewayManager;
use AIArmada\Cashier\Support\VerifiedWebhookHandler;
use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use AIArmada\Chip\Data\EnrichedWebhookPayload;
use AIArmada\Chip\Data\WebhookResult;
use AIArmada\Chip\Services\WebhookService;
use AIArmada\Chip\Webhooks\WebhookEnricher;
use AIArmada\Chip\Webhooks\WebhookRouter;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Laravel\Cashier\Http\Controllers\WebhookController;
use Symfony\Component\HttpFoundation\HeaderBag;

uses(CashierTestCase::class);

function stripeSignature(string $payload, string $secret): string
{
    $timestamp = time();

    return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
}

describe('Webhook signature enforcement', function (): void {
    it('requires the caller to supply the raw body once to the gateway', function (): void {
        $raw = '{"type":"payment_intent.succeeded"}';
        $headers = ['Stripe-Signature' => 't=1,v1=valid'];

        $gatewayMock = Mockery::mock(GatewayContract::class);
        $gatewayMock->shouldReceive('handleWebhook')->once()->with($raw, $headers)->andReturnNull();

        Cashier::shouldReceive('gateway')->once()->with('stripe')->andReturn($gatewayMock);

        SyncWebhook::run('stripe', $raw, $headers);
    });

    it('rejects forged Stripe payloads before dispatching WebhookReceived', function (): void {
        $raw = '{"type":"payment_intent.succeeded"}';

        Cashier::shouldReceive('gateway')->once()->with('stripe')->andReturn(
            new StripeGateway(['webhook_secret' => 'whsec_test'])
        );

        Event::fake();

        expect(fn () => SyncWebhook::run('stripe', $raw, ['Stripe-Signature' => 't=1,v1=forged']))
            ->toThrow(WebhookVerificationException::class);

        Event::assertNotDispatched(WebhookReceived::class);
        Event::assertNotDispatched(WebhookHandled::class);
    });

    it('uses only the verified raw body for events and dispatch', function (): void {
        $raw = '{"event_type":"purchase.paid","id":"purchase_signed"}';
        $verifiedPayload = ['event_type' => 'purchase.paid', 'id' => 'purchase_signed'];

        config()->set('chip.owner.enabled', false);
        $enriched = new EnrichedWebhookPayload('purchase.paid', $verifiedPayload);
        $enricher = Mockery::mock(WebhookEnricher::class);
        $enricher->shouldReceive('enrich')->once()->with('purchase.paid', $verifiedPayload)->andReturn($enriched);
        $router = Mockery::mock(WebhookRouter::class);
        $router->shouldReceive('route')->once()->with('purchase.paid', $enriched)->andReturn(WebhookResult::handled());

        $this->app->instance(DispatchChipWebhookAction::class, new DispatchChipWebhookAction($enricher, $router));

        $gateway = Mockery::mock(ChipGateway::class)->makePartial();
        $gateway->shouldReceive('verifyWebhookSignature')->once()->with($raw, [])->andReturnTrue();

        Cashier::shouldReceive('gateway')->once()->with('chip')->andReturn($gateway);

        Event::fake();

        SyncWebhook::run('chip', $raw);

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->payload === $verifiedPayload);
        Event::assertDispatched(WebhookHandled::class, fn (WebhookHandled $event): bool => $event->payload === $verifiedPayload);
    });

    it('rejects malformed signed JSON before publishing events', function (): void {
        $raw = 'not-json';

        $gateway = Mockery::mock(StripeGateway::class)->makePartial();
        $gateway->shouldReceive('verifyWebhookSignature')->once()->with($raw, [])->andReturnTrue();

        Cashier::shouldReceive('gateway')->once()->with('stripe')->andReturn($gateway);

        Event::fake();

        expect(fn () => SyncWebhook::run('stripe', $raw))
            ->toThrow(WebhookVerificationException::class);

        Event::assertNotDispatched(WebhookReceived::class);
    });

    it('verifies the raw Stripe body before reaching the Cashier controller', function (): void {
        $raw = '{"id":"evt_test"}';

        expect(fn () => (new StripeGateway(['webhook_secret' => 'whsec_test']))->handleWebhook(
            $raw,
            ['Stripe-Signature' => 't=1,v1=forged'],
        ))->toThrow(WebhookVerificationException::class);
    });

    it('forwards the verified raw Stripe body to the Cashier controller', function (): void {
        $raw = '{"id":"evt_test","type":"charge.succeeded"}';

        $controller = Mockery::mock(WebhookController::class);
        $controller->shouldReceive('handleWebhook')
            ->once()
            ->withArgs(fn (Request $request): bool => $request->getContent() === $raw)
            ->andReturn(['handled' => true]);

        $this->app->instance(WebhookController::class, $controller);

        $gateway = Mockery::mock(StripeGateway::class)->makePartial();
        $gateway->shouldReceive('verifyWebhookSignature')->once()->with($raw, [])->andReturnTrue();

        expect($gateway->handleWebhook($raw, []))->toBe(['handled' => true]);
    });

    it('verifies the raw CHIP body before dispatching', function (): void {
        $raw = '{"event_type":"purchase.paid"}';

        $webhookService = Mockery::mock(WebhookService::class);
        $webhookService->shouldReceive('verifySignature')->once()->andReturnFalse();
        $this->app->instance(WebhookService::class, $webhookService);

        expect(fn () => (new ChipGateway([]))->handleWebhook(
            $raw,
            ['X-Signature' => 'forged'],
        ))->toThrow(WebhookVerificationException::class);
    });

    it('accepts mixed-case single-value HeaderBag signatures', function (): void {
        $raw = '{"id":"evt_test"}';
        $secret = 'whsec_test';
        $signature = stripeSignature($raw, $secret);

        $gateway = new StripeGateway(['webhook_secret' => $secret]);

        expect($gateway->verifyWebhookSignature($raw, new HeaderBag(['stripe-signature' => [$signature]])))->toBeTrue()
            ->and($gateway->verifyWebhookSignature($raw, ['STRIPE-SIGNATURE' => [$signature]]))->toBeTrue();
    });

    it('rejects ambiguous duplicate signature headers', function (): void {
        $raw = '{"id":"evt_test"}';

        $gateway = new StripeGateway(['webhook_secret' => 'whsec_test']);

        expect($gateway->verifyWebhookSignature($raw, new HeaderBag([
            'Stripe-Signature' => ['t=1,v1=first', 't=1,v1=second'],
        ])))->toBeFalse();
    });

    it('rejects malformed signature values without throwing', function (): void {
        $raw = '{"type":"charge.succeeded"}';
        $secret = 'whsec_test';
        $signature = stripeSignature($raw, $secret);
        $gateway = new StripeGateway(['webhook_secret' => $secret]);

        expect($gateway->verifyWebhookSignature($raw, new HeaderBag(['Stripe-Signature' => '123'])))->toBeFalse()
            ->and($gateway->verifyWebhookSignature($raw, ['Stripe-Signature' => true]))->toBeFalse()
            ->and($gateway->verifyWebhookSignature($raw, ['Stripe-Signature' => ['', $signature]]))->toBeFalse()
            ->and($gateway->verifyWebhookSignature($raw, ['Stripe-Signature' => [$signature, null]]))->toBeFalse()
            ->and($gateway->verifyWebhookSignature($raw, ['Stripe-Signature' => [$signature, $signature]]))->toBeFalse()
            ->and($gateway->verifyWebhookSignature($raw, [
                'Stripe-Signature' => '',
                'stripe-signature' => $signature,
            ]))->toBeFalse();
    });

    it('never queues the HTTP request with WebhookReceived', function (): void {
        $request = Request::create('/webhook', 'POST', [], [], [], [], '{"type":"x"}');
        $event = new WebhookReceived('stripe', ['type' => 'x'], $request);

        $restored = unserialize(serialize($event));

        expect($restored->gateway)->toBe('stripe')
            ->and($restored->payload)->toBe(['type' => 'x'])
            ->and($restored->request)->toBeNull();
    });
});

describe('Webhook replay command', function (): void {
    it('rejects unknown gateways', function (): void {
        $this->artisan('cashier:webhook:replay', [
            'event-id' => 'evt_test',
            '--gateway' => 'nope',
        ])->assertFailed();
    });

    it('requires an event id', function (): void {
        $this->artisan('cashier:webhook:replay', ['--gateway' => 'stripe'])
            ->expectsOutputToContain('event ID is required')
            ->assertFailed();
    });

    it('refuses CHIP replay without fabricating payloads', function (): void {
        $gatewayManager = Mockery::mock(GatewayManager::class);
        $gatewayManager->shouldReceive('supportsGateway')->with('chip')->andReturnTrue();
        $gatewayManager->shouldReceive('gateway')->with('chip')->andReturn(new ChipGateway([]));
        $this->app->instance(GatewayManager::class, $gatewayManager);

        $this->artisan('cashier:webhook:replay', [
            'event-id' => 'purchase_test',
            '--gateway' => 'chip',
        ])->assertFailed();
    });

    it('supports dry runs without touching gateways', function (): void {
        $this->artisan('cashier:webhook:replay', [
            'event-id' => 'evt_test',
            '--gateway' => 'stripe',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();
    });

    it('replays Stripe events by authenticated event ID only', function (): void {
        $gateway = Mockery::mock(StripeGateway::class, WebhookEventSource::class)->makePartial();
        $gateway->shouldReceive('replayWebhookEvent')->once()->with('evt_test')->andReturn(WebhookResult::handled());
        $gateway->shouldNotReceive('handleWebhook');

        $gatewayManager = Mockery::mock(GatewayManager::class);
        $gatewayManager->shouldReceive('supportsGateway')->with('stripe')->andReturnTrue();
        $gatewayManager->shouldReceive('gateway')->once()->with('stripe')->andReturn($gateway);
        $this->app->instance(GatewayManager::class, $gatewayManager);
        Cashier::swap($gatewayManager);

        $this->artisan('cashier:webhook:replay', [
            'event-id' => 'evt_test',
            '--gateway' => 'stripe',
        ])
            ->expectsOutputToContain('replayed')
            ->assertSuccessful();
    });

    it('rejects replay for a gateway with no provider event source', function (): void {
        $gateway = Mockery::mock(GatewayContract::class);

        $gatewayManager = Mockery::mock(GatewayManager::class);
        $gatewayManager->shouldReceive('gateway')->once()->with('stripe')->andReturn($gateway);
        Cashier::swap($gatewayManager);

        expect(fn () => ReplayWebhook::run('stripe', 'evt_test'))
            ->toThrow(GatewayRetrievalException::class);
    });
});

it('does not announce a failed webhook handler as handled', function (): void {
    Event::fake([WebhookReceived::class, WebhookHandled::class]);

    expect(VerifiedWebhookHandler::handleVerified('stripe', ['id' => 'evt_failed'], static fn (): bool => false))->toBeFalse();

    Event::assertDispatched(WebhookReceived::class);
    Event::assertNotDispatched(WebhookHandled::class);
});
