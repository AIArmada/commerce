<?php

declare(strict_types=1);

use AIArmada\Chip\Data\PaymentData;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Facades\Chip;
use AIArmada\Chip\Facades\ChipSend;
use AIArmada\Chip\Gateways\ChipGateway;
use AIArmada\Chip\Gateways\ChipPaymentIntent;
use AIArmada\Chip\Gateways\ChipWebhookHandler;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Chip\Services\ChipSendService;
use AIArmada\Chip\Services\WebhookService;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentStatus;
use AIArmada\CommerceSupport\EntryPoints\Http\WebhookRequestMapper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;

describe('Chip Facade', function (): void {
    it('resolves the configured collect service through the facade', function (): void {
        config()->set('chip.collect.api_key', 'collect-key');
        config()->set('chip.collect.brand_id', 'brand-123');

        expect(Chip::getFacadeRoot())->toBe(app(ChipCollectService::class));
    });

    it('resolves the configured send service through the facade', function (): void {
        config()->set('chip.send.api_key', 'test-key');
        config()->set('chip.send.api_secret', 'test-secret');
        config()->set('chip.send.environment', 'sandbox');

        expect(ChipSend::getFacadeRoot())->toBe(app(ChipSendService::class));
    });

    it('uses the configured webhook route', function (): void {
        foreach (['/chip/webhooks', '/custom/chip/hook'] as $route) {
            Config::set('chip.webhooks.route', $route);

            expect(Chip::webhookUrl())->toContain($route);
        }
    });
});

describe('ChipWebhookHandler', function (): void {
    beforeEach(function (): void {
        $this->webhookService = Mockery::mock(WebhookService::class);
        $this->collectService = Mockery::mock(ChipCollectService::class);
        $this->handler = new ChipWebhookHandler($this->webhookService, $this->collectService);
    });

    afterEach(function (): void {
        Mockery::close();
    });

    describe('getEventType', function (): void {
        it('returns the documented event type without deriving it from status', function (string $eventType, string $status): void {
            $payload = ['event_type' => $eventType, 'status' => $status];

            if ($eventType === 'purchase.paid') {
                $payload['id'] = 'purchase-123';
            }

            $request = Request::create('/webhook', 'POST', [], [], [], [], json_encode($payload));

            expect($this->handler->getEventType(WebhookRequestMapper::fromRequest($request)))->toBe($eventType);
        })->with([
            ['purchase.paid', 'paid'],
            ['purchase.cancelled', 'cancelled'],
            ['purchase.payment_failure', 'error'],
            ['purchase.payment_failure', 'blocked'],
            ['purchase.hold', 'hold'],
            ['purchase.preauthorized', 'preauthorized'],
            ['purchase.pending_execute', 'pending_execute'],
            ['purchase.pending_refund', 'pending_refund'],
        ]);
    });

    describe('verifyWebhook', function (): void {
        it('returns false when signature is invalid', function (): void {
            $request = Request::create('/webhook', 'POST');

            $this->webhookService->shouldReceive('verifySignature')
                ->once()
                ->withArgs(fn (Request $received): bool => $received->getContent() === $request->getContent() && $received->headers->get('X-Signature') === $request->headers->get('X-Signature'))
                ->andReturn(false);

            expect($this->handler->verifyWebhook(WebhookRequestMapper::fromRequest($request)))->toBeFalse();
        });
    });

    describe('parseWebhook', function (): void {
        it('parses webhook payload correctly', function (): void {
            $request = Request::create('/webhook', 'POST', [], [], [], [], json_encode([
                'id' => 'purchase-123',
                'event_type' => 'purchase.paid',
                'type' => 'purchase',
                'status' => 'paid',
                'reference' => 'REF-123',
                'updated_on' => time(),
            ]));

            $this->webhookService->shouldReceive('parsePayload')
                ->once()
                ->andReturn([
                    'id' => 'purchase-123',
                    'event_type' => 'purchase.paid',
                    'type' => 'purchase',
                    'status' => 'paid',
                    'reference' => 'REF-123',
                    'updated_on' => time(),
                ]);

            $result = $this->handler->parseWebhook(WebhookRequestMapper::fromRequest($request));

            expect($result->paymentId)->toBe('purchase-123');
            expect($result->reference)->toBe('REF-123');
            expect($result->gatewayName)->toBe('chip');
            expect($result->status)->toBe(PaymentStatus::PAID);
        });
    });
});

describe('ChipPaymentIntent', function (): void {
    /**
     * Create a minimal PurchaseData for testing
     */
    function createTestPurchaseData(array $overrides = []): PurchaseData
    {
        return PurchaseData::from(array_merge([
            'id' => 'purchase-' . uniqid(),
            'type' => 'purchase',
            'status' => 'paid',
            'brand_id' => 'brand-123',
            'is_test' => true,
            'created_on' => time(),
            'updated_on' => time(),
            'client' => ['email' => 'test@example.com'],
            'purchase' => ['total' => 10000, 'currency' => 'MYR'],
        ], $overrides));
    }

    it('returns metadata', function (): void {
        $purchase = createTestPurchaseData([
            'purchase' => ['total' => 10000, 'currency' => 'MYR', 'metadata' => ['order_id' => 123]],
        ]);
        $intent = new ChipPaymentIntent($purchase);

        expect($intent->getMetadata())->toBe(['order_id' => 123]);
    });
});

describe('ChipGateway', function (): void {
    beforeEach(function (): void {
        $this->collectService = Mockery::mock(ChipCollectService::class);
        $this->webhookService = Mockery::mock(WebhookService::class);
        $this->gateway = new ChipGateway($this->collectService, $this->webhookService);
    });

    it('reloads the related purchase when refund returns a payment payload', function (): void {
        $refund = PaymentData::from([
            'type' => 'payment',
            'id' => 'payment-refund-123',
            'created_on' => time(),
            'updated_on' => time(),
            'related_to' => [
                'type' => 'purchase',
                'id' => 'purchase-123',
            ],
            'payment' => [
                'amount' => 5000,
                'currency' => 'MYR',
                'net_amount' => 5000,
                'fee_amount' => 0,
                'pending_amount' => 0,
                'payment_type' => 'refund',
                'is_outgoing' => true,
            ],
        ]);
        $purchase = createTestPurchaseData(['id' => 'purchase-123', 'status' => 'refunded']);

        $this->collectService->shouldReceive('refundPurchase')
            ->once()
            ->with('purchase-123', null, 'gateway-refund:purchase-123:full')
            ->andReturn($refund);

        $this->collectService->shouldReceive('getPurchase')
            ->once()
            ->with('purchase-123')
            ->andReturn($purchase);

        $intent = $this->gateway->refundPayment('purchase-123');

        expect($intent)->toBeInstanceOf(ChipPaymentIntent::class);
        expect($intent->getPaymentId())->toBe('purchase-123');
        expect($intent->getStatus())->toBe(PaymentStatus::REFUNDED);
    });
});
