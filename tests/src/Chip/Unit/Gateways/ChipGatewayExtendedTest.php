<?php

declare(strict_types=1);

use AIArmada\Chip\Builders\PurchaseBuilder;
use AIArmada\Chip\Data\PaymentData;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Gateways\ChipGateway;
use AIArmada\Chip\Gateways\ChipPaymentIntent;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Chip\Services\WebhookService;
use AIArmada\CommerceSupport\Contracts\Payment\CheckoutableInterface;
use AIArmada\CommerceSupport\Contracts\Payment\LineItemInterface;
use AIArmada\CommerceSupport\Exceptions\PaymentGatewayException;
use Akaunting\Money\Money;

function gatewayExtendedCheckoutable(string $reference = 'ORDER-1'): CheckoutableInterface
{
    $lineItem = Mockery::mock(LineItemInterface::class);
    $lineItem->shouldReceive('getLineItemName')->andReturn('Item');
    $lineItem->shouldReceive('getLineItemPrice')->andReturn(Money::MYR(1000));
    $lineItem->shouldReceive('getLineItemQuantity')->andReturn(1);
    $lineItem->shouldReceive('getLineItemDiscount')->andReturn(Money::MYR(0));
    $lineItem->shouldReceive('getLineItemTaxPercent')->andReturn(0.0);
    $lineItem->shouldReceive('getLineItemCategory')->andReturn(null);

    $checkoutable = Mockery::mock(CheckoutableInterface::class);
    $checkoutable->shouldReceive('getCheckoutCurrency')->andReturn('MYR');
    $checkoutable->shouldReceive('getCheckoutLineItems')->andReturn([$lineItem]);
    $checkoutable->shouldReceive('getCheckoutSubtotal')->andReturn(Money::MYR(1000));
    $checkoutable->shouldReceive('getCheckoutDiscount')->andReturn(Money::MYR(0));
    $checkoutable->shouldReceive('getCheckoutTax')->andReturn(Money::MYR(0));
    $checkoutable->shouldReceive('getCheckoutTotal')->andReturn(Money::MYR(1000));
    $checkoutable->shouldReceive('getCheckoutReference')->andReturn($reference);
    $checkoutable->shouldReceive('getCheckoutNotes')->andReturn(null);
    $checkoutable->shouldReceive('getCheckoutMetadata')->andReturn([]);

    return $checkoutable;
}

function gatewayExtendedPurchaseData(string $id): PurchaseData
{
    return PurchaseData::from([
        'id' => $id,
        'type' => 'purchase',
        'status' => 'created',
        'is_test' => true,
        'client_id' => 'client-123',
        'created_on' => time(),
        'updated_on' => time(),
    ]);
}

describe('ChipGateway', function (): void {
    beforeEach(function (): void {
        $this->collectService = Mockery::mock(ChipCollectService::class);
        $this->webhookService = Mockery::mock(WebhookService::class);
        $this->gateway = new ChipGateway($this->collectService, $this->webhookService);
    });

    describe('isTestMode', function (): void {
        it('returns true when environment is sandbox', function (): void {
            config(['chip.environment' => 'sandbox']);
            expect($this->gateway->isTestMode())->toBeTrue();
        });

        it('returns false when environment is production', function (): void {
            config(['chip.environment' => 'production']);
            expect($this->gateway->isTestMode())->toBeFalse();
        });
    });

    describe('supports', function (): void {
        it('returns false for unknown features', function (): void {
            expect($this->gateway->supports('unknown_feature'))->toBeFalse();
        });
    });

    describe('getPayment', function (): void {
        it('returns payment intent by ID', function (): void {
            $purchaseData = PurchaseData::from([
                'id' => 'purchase-123',
                'type' => 'purchase',
                'status' => 'paid',
                'is_test' => true,
                'client_id' => 'client-123',
                'created_on' => time(),
                'updated_on' => time(),
            ]);

            $this->collectService->shouldReceive('getPurchase')
                ->with('purchase-123')
                ->andReturn($purchaseData);

            $result = $this->gateway->getPayment('purchase-123');

            expect($result)->toBeInstanceOf(ChipPaymentIntent::class);
            expect($result->getPaymentId())->toBe('purchase-123');
        });

        it('throws PaymentGatewayException when not found', function (): void {
            $this->collectService->shouldReceive('getPurchase')
                ->andThrow(new Exception('Not found'));

            expect(fn () => $this->gateway->getPayment('invalid-id'))
                ->toThrow(PaymentGatewayException::class);
        });
    });

    describe('cancelPayment', function (): void {
        it('cancels a payment by ID', function (): void {
            $purchaseData = PurchaseData::from([
                'id' => 'purchase-123',
                'type' => 'purchase',
                'status' => 'cancelled',
                'is_test' => true,
                'client_id' => 'client-123',
                'created_on' => time(),
                'updated_on' => time(),
            ]);

            $this->collectService->shouldReceive('cancelPurchase')
                ->with('purchase-123')
                ->andReturn($purchaseData);

            $result = $this->gateway->cancelPayment('purchase-123');

            expect($result)->toBeInstanceOf(ChipPaymentIntent::class);
        });

        it('throws PaymentGatewayException on failure', function (): void {
            $this->collectService->shouldReceive('cancelPurchase')
                ->andThrow(new Exception('Cannot cancel'));

            expect(fn () => $this->gateway->cancelPayment('purchase-123'))
                ->toThrow(PaymentGatewayException::class);
        });
    });

    describe('refundPayment', function (): void {
        it('refunds a payment by ID with full amount', function (): void {
            $purchaseData = PurchaseData::from([
                'id' => 'purchase-123',
                'type' => 'purchase',
                'status' => 'refunded',
                'is_test' => true,
                'client_id' => 'client-123',
                'created_on' => time(),
                'updated_on' => time(),
            ]);

            $this->collectService->shouldReceive('refundPurchase')
                ->with('purchase-123', null)
                ->andReturn($purchaseData);

            $result = $this->gateway->refundPayment('purchase-123');

            expect($result)->toBeInstanceOf(ChipPaymentIntent::class);
        });

        it('refunds a payment with partial amount', function (): void {
            $purchaseData = PurchaseData::from([
                'id' => 'purchase-123',
                'type' => 'purchase',
                'status' => 'refunded',
                'is_test' => true,
                'client_id' => 'client-123',
                'created_on' => time(),
                'updated_on' => time(),
            ]);

            $amount = Money::MYR(5000);

            $this->collectService->shouldReceive('refundPurchase')
                ->with('purchase-123', 5000)
                ->andReturn($purchaseData);

            $result = $this->gateway->refundPayment('purchase-123', $amount);

            expect($result)->toBeInstanceOf(ChipPaymentIntent::class);
        });

        it('allows repeated same-amount partial refunds without a derived idempotency key', function (): void {
            $purchaseData = PurchaseData::from([
                'id' => 'purchase-123',
                'type' => 'purchase',
                'status' => 'refunded',
                'is_test' => true,
                'client_id' => 'client-123',
                'created_on' => time(),
                'updated_on' => time(),
            ]);

            $this->collectService->shouldReceive('refundPurchase')
                ->twice()
                ->with('purchase-123', 5000)
                ->andReturn($purchaseData);

            $first = $this->gateway->refundPayment('purchase-123', Money::MYR(5000));
            $second = $this->gateway->refundPayment('purchase-123', Money::MYR(5000));

            expect($first)->toBeInstanceOf(ChipPaymentIntent::class)
                ->and($second)->toBeInstanceOf(ChipPaymentIntent::class);
        });

        it('throws PaymentGatewayException on failure', function (): void {
            $this->collectService->shouldReceive('refundPurchase')
                ->andThrow(new Exception('Cannot refund'));

            expect(fn () => $this->gateway->refundPayment('purchase-123'))
                ->toThrow(PaymentGatewayException::class);
        });

        it('surfaces retrieval failure distinctly after a successful refund', function (): void {
            $refund = PaymentData::from([
                'type' => 'payment',
                'id' => 'payment-refund-123',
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

            $this->collectService->shouldReceive('refundPurchase')
                ->once()
                ->with('purchase-123', 5000)
                ->andReturn($refund);

            $this->collectService->shouldReceive('getPurchase')
                ->once()
                ->with('purchase-123')
                ->andThrow(new Exception('fetch failed'));

            try {
                $this->gateway->refundPayment('purchase-123', Money::MYR(5000));
                $this->fail('Expected retrieval failure to be surfaced.');
            } catch (PaymentGatewayException $exception) {
                expect($exception->getErrorCode())->toBe('refund_retrieval_failed')
                    ->and($exception->getMessage())->toContain('succeeded');
            }
        });
    });

    describe('createPayment', function (): void {
        it('forwards distinct idempotency keys to purchase creation', function (): void {
            $service = Mockery::mock(ChipCollectService::class);
            $service->shouldReceive('purchase')
                ->twice()
                ->andReturnUsing(fn (): PurchaseBuilder => new PurchaseBuilder($service));

            $service->shouldReceive('createPurchase')
                ->twice()
                ->withArgs(function (array $data, ?string $key): bool {
                    return is_string($key) && in_array($key, ['retry-key-a', 'retry-key-b'], true);
                })
                ->andReturnUsing(fn (array $data, ?string $key): PurchaseData => gatewayExtendedPurchaseData(
                    $key === 'retry-key-a' ? 'purchase-a' : 'purchase-b'
                ));

            $gateway = new ChipGateway($service, Mockery::mock(WebhookService::class));
            $checkoutable = gatewayExtendedCheckoutable();

            $first = $gateway->createPayment($checkoutable, null, ['idempotency_key' => 'retry-key-a']);
            $second = $gateway->createPayment($checkoutable, null, ['idempotency_key' => 'retry-key-b']);

            expect($first->getPaymentId())->toBe('purchase-a')
                ->and($second->getPaymentId())->toBe('purchase-b');
        });
    });

    describe('capturePayment', function (): void {
        it('captures a preauthorized payment', function (): void {
            $purchaseData = PurchaseData::from([
                'id' => 'purchase-123',
                'type' => 'purchase',
                'status' => 'paid',
                'is_test' => true,
                'client_id' => 'client-123',
                'created_on' => time(),
                'updated_on' => time(),
            ]);

            $this->collectService->shouldReceive('capturePurchase')
                ->with('purchase-123', null)
                ->andReturn($purchaseData);

            $result = $this->gateway->capturePayment('purchase-123');

            expect($result)->toBeInstanceOf(ChipPaymentIntent::class);
        });

        it('captures a payment with specific amount', function (): void {
            $purchaseData = PurchaseData::from([
                'id' => 'purchase-123',
                'type' => 'purchase',
                'status' => 'paid',
                'is_test' => true,
                'client_id' => 'client-123',
                'created_on' => time(),
                'updated_on' => time(),
            ]);

            $amount = Money::MYR(7500);

            $this->collectService->shouldReceive('capturePurchase')
                ->with('purchase-123', 7500)
                ->andReturn($purchaseData);

            $result = $this->gateway->capturePayment('purchase-123', $amount);

            expect($result)->toBeInstanceOf(ChipPaymentIntent::class);
        });

        it('throws PaymentGatewayException on failure', function (): void {
            $this->collectService->shouldReceive('capturePurchase')
                ->andThrow(new Exception('Cannot capture'));

            expect(fn () => $this->gateway->capturePayment('purchase-123'))
                ->toThrow(PaymentGatewayException::class);
        });
    });

    describe('getPaymentMethods', function (): void {
        it('returns payment methods from service', function (): void {
            $methods = [
                ['code' => 'fpx', 'name' => 'FPX'],
                ['code' => 'card', 'name' => 'Credit/Debit Card'],
            ];

            $this->collectService->shouldReceive('getPaymentMethods')
                ->with([])
                ->andReturn($methods);

            $result = $this->gateway->getPaymentMethods();

            expect($result)->toBe($methods);
        });

        it('passes filters to service', function (): void {
            $filters = ['currency' => 'MYR'];
            $methods = [['code' => 'fpx', 'name' => 'FPX']];

            $this->collectService->shouldReceive('getPaymentMethods')
                ->with($filters)
                ->andReturn($methods);

            $result = $this->gateway->getPaymentMethods($filters);

            expect($result)->toBe($methods);
        });
    });
});
