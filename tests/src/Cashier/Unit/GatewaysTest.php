<?php

declare(strict_types=1);

use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Drivers\AbstractGateway;
use AIArmada\Cashier\Drivers\ChipGateway;
use AIArmada\Cashier\Drivers\StripeGateway;
use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use AIArmada\Chip\Contracts\ChipCustomerDirectoryInterface;
use AIArmada\Chip\Data\EnrichedWebhookPayload;
use AIArmada\Chip\Data\WebhookResult;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Chip\Services\WebhookService;
use AIArmada\Chip\Webhooks\WebhookEnricher;
use AIArmada\Chip\Webhooks\WebhookRouter;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\ChiplessBillableUser;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\ChipBillableUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Laravel\Cashier\Http\Controllers\WebhookController;

uses(CashierTestCase::class);

describe('Gateways', function (): void {
    describe('StripeGateway', function (): void {
        it('extends AbstractGateway', function (): void {
            $gateway = $this->gatewayManager->gateway('stripe');

            expect($gateway)->toBeInstanceOf(AbstractGateway::class);
        });

        it('fails closed when webhook secret is missing', function (): void {
            $gateway = new StripeGateway(['webhook_secret' => null]);

            $result = $gateway->verifyWebhookSignature('{"id":"evt_test"}', [
                'Stripe-Signature' => 't=1,v1=abc',
            ]);

            expect($result)->toBeFalse();
        });

        it('fails closed when signature header is missing', function (): void {
            $gateway = new StripeGateway(['webhook_secret' => 'whsec_test']);

            $result = $gateway->verifyWebhookSignature('{"id":"evt_test"}', []);

            expect($result)->toBeFalse();
        });

        it('passes the Stripe signature to the Cashier webhook controller', function (): void {
            $controller = Mockery::mock(WebhookController::class);
            $controller->shouldReceive('handleWebhook')
                ->once()
                ->withArgs(function (Request $request): bool {
                    return $request->headers->get('Stripe-Signature') === 't=1,v1=test';
                })
                ->andReturn(['handled' => true]);

            $this->app->instance(WebhookController::class, $controller);

            $raw = '{"id":"evt_test","type":"charge.succeeded","data":{"object":{}}}';

            $gateway = Mockery::mock(StripeGateway::class)->makePartial();
            $gateway->shouldReceive('verifyWebhookSignature')->once()->with($raw, ['Stripe-Signature' => 't=1,v1=test'])->andReturnTrue();

            $result = $gateway->handleWebhook(
                $raw,
                ['Stripe-Signature' => 't=1,v1=test'],
            );

            expect($result)->toBe(['handled' => true]);
        });
    });

    describe('ChipGateway', function (): void {
        it('extends AbstractGateway', function (): void {
            $gateway = $this->gatewayManager->gateway('chip');

            expect($gateway)->toBeInstanceOf(AbstractGateway::class);
        });

        it('implements GatewayContract', function (): void {
            $gateway = $this->gatewayManager->gateway('chip');

            expect($gateway)->toBeInstanceOf(GatewayContract::class);
        });

        it('resolves its client through cashier-chip', function (): void {
            $client = Mockery::mock(ChipCollectService::class);
            $this->app->instance(ChipCollectService::class, $client);

            expect((new ChipGateway([]))->client())->toBe($client);
        });

        it('delegates webhook verification to the CHIP webhook service', function (): void {
            $payload = '{"event_type":"purchase.paid"}';
            $webhookService = Mockery::mock(WebhookService::class);
            $webhookService->shouldReceive('verifySignature')
                ->once()
                ->withArgs(function (Request $request) use ($payload): bool {
                    return $request->getContent() === $payload
                        && $request->headers->get('X-Signature') === 'chip-signature';
                })
                ->andReturnTrue();

            $this->app->instance(WebhookService::class, $webhookService);

            expect((new ChipGateway([]))->verifyWebhookSignature($payload, [
                'X-Signature' => 'chip-signature',
            ]))->toBeTrue();
        });

        it('delegates webhook handling to the CHIP dispatcher', function (): void {
            $payload = ['event_type' => 'purchase.paid', 'id' => 'purchase_test'];
            $raw = '{"event_type":"purchase.paid","id":"purchase_test"}';
            config()->set('chip.owner.enabled', false);
            $enriched = new EnrichedWebhookPayload('purchase.paid', $payload);
            $enricher = Mockery::mock(WebhookEnricher::class);
            $enricher->shouldReceive('enrich')->once()->with('purchase.paid', $payload)->andReturn($enriched);
            $router = Mockery::mock(WebhookRouter::class);
            $router->shouldReceive('route')->once()->with('purchase.paid', $enriched)->andReturn(WebhookResult::handled());

            $this->app->instance(DispatchChipWebhookAction::class, new DispatchChipWebhookAction($enricher, $router));

            $gateway = Mockery::mock(ChipGateway::class)->makePartial();
            $gateway->shouldReceive('verifyWebhookSignature')->once()->with($raw, [])->andReturnTrue();

            expect($gateway->handleWebhook($raw))->toBeInstanceOf(WebhookResult::class);
        });

        it('does not forward stripe-style arguments into chip billable payment and invoice methods', function (): void {
            $gateway = $this->gatewayManager->gateway('chip');
            $user = new ChipBillableUser;

            $paymentMethods = $gateway->paymentMethods($user, 'card');
            $invoices = $gateway->invoices($user, ['include_pending' => true]);

            expect($paymentMethods)->toHaveCount(2)
                ->and($invoices)->toHaveCount(2);
        });

        it('does not assume a chip_id column when resolving billables', function (): void {
            Schema::create('chipless_billables', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamps();
            });

            config([
                'cashier.models.billable' => ChiplessBillableUser::class,
                'cashier-chip.owner.enabled' => false,
            ]);

            $directory = Mockery::mock(ChipCustomerDirectoryInterface::class);
            $directory->shouldReceive('findByChipCustomerId')
                ->once()
                ->with('cli_missing', null)
                ->andReturn(null);

            $this->app->instance(ChipCustomerDirectoryInterface::class, $directory);

            $gateway = $this->gatewayManager->gateway('chip');

            expect($gateway->findBillable('cli_missing'))->toBeNull();
        });

        it('forwards the explicit setup idempotency key to the CHIP billable hook', function (): void {
            $gateway = $this->gatewayManager->gateway('chip');
            $user = new class extends ChipBillableUser
            {
                /** @var array<string, mixed> */
                public array $setupOptions = [];

                /**
                 * @param  array<string, mixed>  $options
                 * @return array<string, mixed>
                 */
                public function createSetupPurchase(array $options = []): array
                {
                    $this->setupOptions = $options;

                    return $options;
                }
            };

            $options = [
                'idempotency_key' => 'setup-attempt-1',
                'success_url' => 'https://example.test/success',
            ];

            expect($gateway->createSetupIntent($user, $options))
                ->toBe($options)
                ->and($user->setupOptions)
                ->toBe($options);
        });

        it('rejects a missing CHIP setup key before invoking the billable hook', function (): void {
            $gateway = $this->gatewayManager->gateway('chip');
            $user = new class extends ChipBillableUser
            {
                public bool $setupPurchaseCalled = false;

                public function createSetupPurchase(array $options = []): mixed
                {
                    $this->setupPurchaseCalled = true;

                    return null;
                }
            };

            expect(fn () => $gateway->createSetupIntent($user))
                ->toThrow(InvalidArgumentException::class, 'An idempotency_key option is required');

            expect($user->setupPurchaseCalled)->toBeFalse();
        });
    });
});
