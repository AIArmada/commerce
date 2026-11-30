<?php

declare(strict_types=1);

use AIArmada\Checkout\Actions\ProcessCheckoutPaymentNotification;
use AIArmada\Checkout\CheckoutServiceProvider;
use AIArmada\Checkout\Data\PaymentAttemptClaim;
use AIArmada\Checkout\Data\PaymentClaimStatus;
use AIArmada\Checkout\Data\PaymentRequest;
use AIArmada\Checkout\Data\PaymentStatus as CheckoutPaymentStatus;
use AIArmada\Checkout\Drivers\Payment\CheckoutSessionCheckoutable;
use AIArmada\Checkout\Drivers\Payment\PaymentGatewayAdapter;
use AIArmada\Checkout\EntryPoints\Webhooks\CheckoutSpatieSignatureValidator;
use AIArmada\Checkout\EntryPoints\Webhooks\CheckoutWebhookProfile;
use AIArmada\Checkout\EntryPoints\Webhooks\ProcessCheckoutWebhook;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\Checkout\Runtime\PaymentGatewayResolverInterface;
use AIArmada\Checkout\Runtime\PaymentProcessorInterface;
use AIArmada\Checkout\Runtime\ResolvesProviderCustomerInterface;
use AIArmada\Checkout\Services\CheckoutStepRegistry;
use AIArmada\Checkout\Services\PaymentGatewayResolver;
use AIArmada\Checkout\States\AwaitingPayment;
use AIArmada\Checkout\Support\CheckoutPaymentReference;
use AIArmada\Checkout\Support\CheckoutResultFactory;
use AIArmada\Checkout\Support\CheckoutWebhookRegistry;
use AIArmada\Checkout\Support\PaymentRequestBuilder;
use AIArmada\Checkout\Support\RegisterTaggedPaymentProcessors;
use AIArmada\CommerceSupport\Contracts\Payment\CheckoutableInterface;
use AIArmada\CommerceSupport\Contracts\Payment\CustomerInterface;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentGatewayInterface;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentIntentInterface;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentStatus;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookPayload;
use AIArmada\CommerceSupport\Data\WebhookRequestData;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\WebhookClient\Models\WebhookCall;
use Spatie\WebhookClient\WebhookConfig;
use Spatie\WebhookClient\WebhookConfigRepository;

use function Pest\Laravel\mock;

function makeFakeThirdPartyGateway(string $name = 'toyyibpay', string $secret = 'toyyib-secret'): PaymentGatewayInterface
{
    $webhookHandler = new class($name, $secret) implements WebhookHandlerInterface
    {
        public function __construct(
            private readonly string $gatewayName,
            private readonly string $secret,
        ) {}

        public function verifyWebhook(WebhookRequestData $request): bool
        {
            $signature = $request->header('X-Toyyib-Signature');

            if ($signature === null || $signature === '') {
                return false;
            }

            return hash_equals(hash_hmac('sha256', $request->body, $this->secret), $signature);
        }

        public function parseWebhook(WebhookRequestData $request): WebhookPayload
        {
            $data = json_decode($request->body, true, 512, JSON_THROW_ON_ERROR);

            return new WebhookPayload(
                eventType: (string) ($data['event'] ?? 'bill.paid'),
                paymentId: (string) ($data['billcode'] ?? ''),
                status: ($data['status_id'] ?? null) === '1' ? PaymentStatus::PAID : PaymentStatus::FAILED,
                reference: is_string($data['order_id'] ?? null) ? $data['order_id'] : null,
                gatewayName: $this->gatewayName,
                occurredAt: CarbonImmutable::now(),
                rawData: $data,
                amount: isset($data['amount']) ? (int) $data['amount'] : null,
                currency: is_string($data['currency'] ?? null) ? $data['currency'] : 'MYR',
                eventId: is_string($data['transaction_id'] ?? null) ? $data['transaction_id'] : null,
                metadata: is_array($data['meta'] ?? null) ? $data['meta'] : [],
            );
        }

        public function getEventType(WebhookRequestData $request): string
        {
            $data = json_decode($request->body, true);

            return is_array($data) && is_string($data['event'] ?? null) ? $data['event'] : 'unknown';
        }

        public function isPaymentEvent(WebhookRequestData $request): bool
        {
            $data = json_decode($request->body, true);

            return is_array($data) && isset($data['billcode'], $data['status_id']);
        }

        public function getPaymentFromWebhook(WebhookRequestData $request): ?PaymentIntentInterface
        {
            return null;
        }

        public function getSignatureHeaders(): array
        {
            return ['x-toyyib-signature'];
        }
    };

    return new class($name, $webhookHandler) implements PaymentGatewayInterface
    {
        public function __construct(
            private readonly string $name,
            private readonly WebhookHandlerInterface $webhookHandler,
        ) {}

        public function getName(): string
        {
            return $this->name;
        }

        public function getDisplayName(): string
        {
            return 'ToyyibPay';
        }

        public function isTestMode(): bool
        {
            return true;
        }

        public function createPayment(
            CheckoutableInterface $checkoutable,
            ?CustomerInterface $customer = null,
            array $options = [],
        ): PaymentIntentInterface {
            return $this->intent(
                paymentId: 'tb_bill_001',
                reference: $checkoutable->getCheckoutReference(),
                amount: $checkoutable->getCheckoutTotal(),
                status: PaymentStatus::PENDING,
                checkoutUrl: 'https://toyyibpay.test/tb_bill_001',
                metadata: $options['metadata'] ?? [],
            );
        }

        public function getPayment(string $paymentId): PaymentIntentInterface
        {
            return $this->intent(
                paymentId: $paymentId,
                reference: null,
                amount: new Money(10000, new Currency('MYR')),
                status: PaymentStatus::PAID,
                checkoutUrl: null,
            );
        }

        public function cancelPayment(string $paymentId): PaymentIntentInterface
        {
            return $this->intent(
                paymentId: $paymentId,
                reference: null,
                amount: new Money(10000, new Currency('MYR')),
                status: PaymentStatus::CANCELLED,
                checkoutUrl: null,
            );
        }

        public function refundPayment(string $paymentId, ?Money $amount = null): PaymentIntentInterface
        {
            return $this->intent(
                paymentId: $paymentId,
                reference: null,
                amount: $amount ?? new Money(10000, new Currency('MYR')),
                status: PaymentStatus::REFUNDED,
                checkoutUrl: null,
            );
        }

        public function capturePayment(string $paymentId, ?Money $amount = null): PaymentIntentInterface
        {
            return $this->getPayment($paymentId);
        }

        public function getPaymentMethods(array $filters = []): array
        {
            return ['fpx'];
        }

        public function supports(string $feature): bool
        {
            return in_array($feature, ['refunds', 'webhooks', 'hosted_checkout'], true);
        }

        public function getWebhookHandler(): WebhookHandlerInterface
        {
            return $this->webhookHandler;
        }

        /** @param  array<string, mixed>  $metadata */
        private function intent(
            string $paymentId,
            ?string $reference,
            Money $amount,
            PaymentStatus $status,
            ?string $checkoutUrl,
            array $metadata = [],
        ): PaymentIntentInterface {
            return new class($paymentId, $reference, $amount, $status, $checkoutUrl, $this->name, $metadata) implements PaymentIntentInterface
            {
                /** @param  array<string, mixed>  $metadata */
                public function __construct(
                    private readonly string $paymentId,
                    private readonly ?string $reference,
                    private readonly Money $amount,
                    private readonly PaymentStatus $status,
                    private readonly ?string $checkoutUrl,
                    private readonly string $gatewayName,
                    private readonly array $metadata,
                ) {}

                public function getPaymentId(): string
                {
                    return $this->paymentId;
                }

                public function getReference(): ?string
                {
                    return $this->reference;
                }

                public function getAmount(): Money
                {
                    return $this->amount;
                }

                public function getStatus(): PaymentStatus
                {
                    return $this->status;
                }

                public function getCheckoutUrl(): ?string
                {
                    return $this->checkoutUrl;
                }

                public function getSuccessUrl(): ?string
                {
                    return null;
                }

                public function getFailureUrl(): ?string
                {
                    return null;
                }

                public function isPaid(): bool
                {
                    return $this->status === PaymentStatus::PAID;
                }

                public function isPending(): bool
                {
                    return $this->status->isPending();
                }

                public function isFailed(): bool
                {
                    return $this->status === PaymentStatus::FAILED;
                }

                public function isCancelled(): bool
                {
                    return $this->status === PaymentStatus::CANCELLED;
                }

                public function isRefunded(): bool
                {
                    return $this->status === PaymentStatus::REFUNDED;
                }

                public function getRefundableAmount(): Money
                {
                    return $this->amount;
                }

                public function isTest(): bool
                {
                    return true;
                }

                public function getGatewayName(): string
                {
                    return $this->gatewayName;
                }

                public function getCreatedAt(): DateTimeInterface
                {
                    return CarbonImmutable::now();
                }

                public function getUpdatedAt(): DateTimeInterface
                {
                    return CarbonImmutable::now();
                }

                public function getPaidAt(): ?DateTimeInterface
                {
                    return $this->isPaid() ? CarbonImmutable::now() : null;
                }

                public function getMetadata(): array
                {
                    return $this->metadata;
                }

                public function getRawResponse(): array
                {
                    return ['id' => $this->paymentId];
                }
            };
        }
    };
}

describe('Third-party payment gateway native support', function (): void {
    it('auto-adapts tagged commerce-support PaymentGatewayInterface implementations', function (): void {
        $gateway = makeFakeThirdPartyGateway('toyyibpay');
        $binding = get_class($gateway) . '.toyyibpay';
        app()->instance($binding, $gateway);
        app()->tag($binding, RegisterTaggedPaymentProcessors::GATEWAY_TAG);

        $resolver = new PaymentGatewayResolver;
        app(RegisterTaggedPaymentProcessors::class)->register($resolver);

        expect($resolver->hasGateway('toyyibpay'))->toBeTrue()
            ->and($resolver->resolve('toyyibpay'))->toBeInstanceOf(PaymentGatewayAdapter::class);
    });

    it('boots with only a third-party gateway and accepts its signed webhook on the parameterized route', function (): void {
        Queue::fake();

        foreach (['chip', 'cashier', 'cashier-chip'] as $identifier) {
            config()->set("checkout.payment.gateways.{$identifier}.enabled", false);
        }

        config()->set('checkout.webhooks.verify_signature', true);
        $gateway = makeFakeThirdPartyGateway('toyyibpay');
        $binding = get_class($gateway) . '.toyyibpay-only';
        app()->instance($binding, $gateway);
        app()->tag($binding, RegisterTaggedPaymentProcessors::GATEWAY_TAG);

        // Resolve Spatie before the checkout boot callback refreshes its configs.
        app(WebhookConfigRepository::class);
        app()->forgetInstance(PaymentGatewayResolver::class);
        app()->forgetInstance(CheckoutWebhookRegistry::class);
        app()->forgetInstance(CheckoutStepRegistry::class);

        (new CheckoutServiceProvider(app()))->bootingPackage();

        $resolver = app(PaymentGatewayResolverInterface::class);
        expect(array_keys($resolver->getAvailable()))->toBe(['toyyibpay'])
            ->and($resolver->getDefaultGateway())->toBe('toyyibpay')
            ->and(app(WebhookConfigRepository::class)->getConfig('checkout.webhook.toyyibpay')->name)->toBe('checkout.webhook.toyyibpay');

        $payload = json_encode([
            'event' => 'bill.paid',
            'billcode' => 'tb_boot_001',
            'status_id' => '1',
            'order_id' => 'chk_' . Str::uuid(),
        ], JSON_THROW_ON_ERROR);

        $response = $this->call('POST', route('checkout.webhook.gateway', ['gateway' => 'toyyibpay']), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TOYYIB_SIGNATURE' => hash_hmac('sha256', $payload, 'toyyib-secret'),
        ], $payload);

        $response->assertOk();
        expect(WebhookCall::query()->where('name', 'checkout.webhook.toyyibpay')->exists())->toBeTrue();
    });

    it('exposes a reconciled net settlement line even when checkout has shipping, tax and discounts', function (): void {
        $session = new CheckoutSession;
        $session->setAttribute('id', (string) Str::uuid());
        $session->subtotal = 10000;
        $session->discount_total = 1000;
        $session->tax_total = 600;

        $checkoutable = new CheckoutSessionCheckoutable($session, new PaymentRequest(amount: 10100, currency: 'MYR'));
        $items = iterator_to_array($checkoutable->getCheckoutLineItems(), false);

        expect($items)->toHaveCount(1)
            ->and((int) $items[0]->getLineItemPrice()->getAmount())->toBe(10100)
            ->and((int) $checkoutable->getCheckoutSubtotal()->getAmount())->toBe(10100)
            ->and((int) $checkoutable->getCheckoutDiscount()->getAmount())->toBe(0)
            ->and((int) $checkoutable->getCheckoutTax()->getAmount())->toBe(0)
            ->and((int) $checkoutable->getCheckoutTotal()->getAmount())->toBe(10100);
    });

    it('freezes the third-party processor customer identifier into the request', function (): void {
        $billable = new CheckoutSession;
        $billable->setAttribute('id', (string) Str::uuid());
        $session = new CheckoutSession;
        $session->setAttribute('id', (string) Str::uuid());
        $session->setRelation('billable', $billable);
        $session->setRelation('customer', null);
        $session->billing_data = ['email' => 'buyer@example.com'];

        $processor = Mockery::mock(PaymentProcessorInterface::class . ', ' . ResolvesProviderCustomerInterface::class);
        $processor->shouldReceive('resolveProviderCustomerId')->once()->with($billable, $session, null)->andReturn('customer_external_123');

        $resolver = new PaymentGatewayResolver;
        $resolver->register('third-party', $processor);
        app()->instance(PaymentGatewayResolverInterface::class, $resolver);

        $claim = new PaymentAttemptClaim(
            status: PaymentClaimStatus::Claimed,
            number: 1,
            gateway: 'third-party',
            amount: 1000,
            currency: 'MYR',
        );

        $request = (new PaymentRequestBuilder)->build($session, $claim);

        expect($request->providerCustomerId)->toBe('customer_external_123')
            ->and($request->providerCustomerFrozen)->toBeTrue()
            ->and($request->clientFrozen)->toBeTrue();
    });

    it('creates redirect payment, checks status, refunds, and voids via PaymentGatewayAdapter', function (): void {
        $adapter = new PaymentGatewayAdapter(makeFakeThirdPartyGateway('toyyibpay'));
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'third-party-adapter-cart',
            'currency' => 'MYR',
            'subtotal' => 10000,
            'grand_total' => 10000,
            'selected_payment_gateway' => 'toyyibpay',
        ]);

        $request = new PaymentRequest(
            amount: 10000,
            currency: 'MYR',
            gateway: 'toyyibpay',
            description: 'Order checkout',
            customerEmail: 'buyer@example.com',
            customerName: 'Amina',
        );

        $created = $adapter->createPayment($session, $request);
        $status = $adapter->checkStatus('tb_bill_001');
        $refunded = $adapter->refundInCurrency('tb_bill_001', 10000, 'MYR', 'Customer request');
        $voided = $adapter->voidPayment('tb_bill_001', 'Cancelled');

        expect($created->requiresRedirect())->toBeTrue()
            ->and($created->paymentId)->toBe('tb_bill_001')
            ->and($created->redirectUrl)->toBe('https://toyyibpay.test/tb_bill_001')
            ->and($status->status)->toBe(CheckoutPaymentStatus::Completed)
            ->and($status->transactionId)->toBe('tb_bill_001')
            ->and($refunded->status)->toBe(CheckoutPaymentStatus::Refunded)
            ->and($voided->status)->toBe(CheckoutPaymentStatus::Cancelled);
    });

    it('verifies and processes webhooks for third-party gateways using custom signature headers', function (): void {
        $adapter = new PaymentGatewayAdapter(makeFakeThirdPartyGateway('toyyibpay', 'toyyib-secret'));
        $resolver = new PaymentGatewayResolver;
        $resolver->register('toyyibpay', $adapter);
        app()->instance(PaymentGatewayResolverInterface::class, $resolver);

        $registry = new CheckoutWebhookRegistry($resolver);
        $definitions = $registry->definitions();

        expect($definitions)->toHaveKey('toyyibpay')
            ->and($definitions['toyyibpay']['headers'])->toBe(['x-toyyib-signature'])
            ->and($definitions['toyyibpay']['gateways'])->toBe(['toyyibpay']);

        $session = CheckoutSession::forceCreate([
            'cart_id' => 'third-party-webhook-cart',
            'status' => AwaitingPayment::class,
            'currency' => 'MYR',
            'grand_total' => 10000,
            'selected_payment_gateway' => 'toyyibpay',
        ]);

        $body = json_encode([
            'id' => 'webhook-delivery-999',
            'event' => 'bill.paid',
            'billcode' => 'tb_bill_999',
            'transaction_id' => 'txn_999',
            'status_id' => '1',
            'order_id' => CheckoutPaymentReference::forSession($session),
            'amount' => 10000,
            'currency' => 'MYR',
        ], JSON_THROW_ON_ERROR);

        $signature = hash_hmac('sha256', $body, 'toyyib-secret');
        $request = Request::create(
            '/webhooks/toyyibpay',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TOYYIB_SIGNATURE' => $signature],
            $body,
        );

        $spatieConfig = new WebhookConfig([
            'name' => 'checkout.webhook.toyyibpay',
            'signing_secret' => '',
            'signature_header_name' => 'x-toyyib-signature',
            'signature_validator' => CheckoutSpatieSignatureValidator::class,
            'webhook_profile' => CheckoutWebhookProfile::class,
            'webhook_model' => WebhookCall::class,
            'process_webhook_job' => ProcessCheckoutWebhook::class,
        ]);

        $validator = new CheckoutSpatieSignatureValidator($registry);
        expect($validator->isValid($request, $spatieConfig))->toBeTrue();

        $parsed = $adapter->getWebhookHandler()->parseWebhook(new WebhookRequestData($body));
        $checkoutService = mock(CheckoutServiceInterface::class);
        $checkoutService->shouldReceive('handlePaymentCallback')
            ->once()
            ->withArgs(fn (CheckoutSession $s, string $type, array $payload): bool => $s->id === $session->id && $type === 'success' && ($payload['payment_id'] ?? null) === 'tb_bill_999')
            ->andReturn(CheckoutResultFactory::success($session));
        app()->instance(CheckoutServiceInterface::class, $checkoutService);

        app(ProcessCheckoutPaymentNotification::class)->handle(
            payload: $parsed->rawData,
            expectedGateways: ['toyyibpay'],
            webhookPayload: $parsed,
        );
    });

    it('registers dynamic GET and POST callback routes for any third-party gateway', function (): void {
        expect(Route::has('checkout.payment.gateway.success'))->toBeTrue()
            ->and(Route::has('checkout.payment.gateway.failure'))->toBeTrue()
            ->and(Route::has('checkout.payment.gateway.cancel'))->toBeTrue();

        $successRoute = Route::getRoutes()->getByName('checkout.payment.gateway.success');
        expect($successRoute?->methods())->toContain('GET', 'POST');
    });
});
