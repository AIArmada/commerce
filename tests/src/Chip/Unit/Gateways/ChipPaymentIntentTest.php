<?php

declare(strict_types=1);

use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Gateways\ChipPaymentIntent;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentIntentInterface;
use Akaunting\Money\Money;

describe('ChipPaymentIntent', function (): void {
    beforeEach(function (): void {
        $this->purchaseData = [
            'id' => 'purchase-123',
            'reference' => 'ORDER-001',
            'status' => 'paid',
            'is_test' => true,
            'checkout_url' => 'https://gate.chip-in.asia/checkout/purchase-123',
            'success_redirect' => 'https://example.com/success',
            'failure_redirect' => 'https://example.com/failed',
            'marked_as_paid' => false,
            'created_on' => time(),
            'updated_on' => time(),
            'purchase' => [
                'currency' => 'MYR',
                'total' => 10000,
                'products' => [],
            ],
        ];
    });

    it('maps the purchase into the public payment intent contract', function (): void {
        $purchase = PurchaseData::from($this->purchaseData);
        $intent = new ChipPaymentIntent($purchase);
        $amount = $intent->getAmount();
        $rawResponse = $intent->getRawResponse();

        expect($intent)->toBeInstanceOf(PaymentIntentInterface::class)
            ->and($intent->getPaymentId())->toBe('purchase-123')
            ->and($intent->getReference())->toBe('ORDER-001')
            ->and($amount)->toBeInstanceOf(Money::class)
            ->and($amount->getAmount())->toBe(10000)
            ->and($intent->getCheckoutUrl())->toBe('https://gate.chip-in.asia/checkout/purchase-123')
            ->and($intent->getSuccessUrl())->toBe('https://example.com/success')
            ->and($intent->getFailureUrl())->toBe('https://example.com/failed')
            ->and($intent->isTest())->toBeTrue()
            ->and($rawResponse)->toBeArray()
            ->and($rawResponse['id'])->toBe('purchase-123')
            ->and($intent->getPurchase())->toBe($purchase);
    });

    it('maps distinct creation and update timestamps', function (): void {
        $data = array_merge($this->purchaseData, ['created_on' => 1704067200, 'updated_on' => 1704070800]);
        $purchase = PurchaseData::from($data);
        $intent = new ChipPaymentIntent($purchase);

        expect($intent->getCreatedAt())->toBeInstanceOf(DateTimeInterface::class)
            ->and($intent->getCreatedAt()->getTimestamp())->toBe(1704067200)
            ->and($intent->getUpdatedAt())->toBeInstanceOf(DateTimeInterface::class)
            ->and($intent->getUpdatedAt()->getTimestamp())->toBe(1704070800);
    });

    describe('refundable amount', function (): void {
        it('returns refundable amount as Money', function (): void {
            $data = array_merge($this->purchaseData, ['refundable_amount' => 5000]);
            $purchase = PurchaseData::from($data);
            $intent = new ChipPaymentIntent($purchase);

            $refundable = $intent->getRefundableAmount();

            expect($refundable)->toBeInstanceOf(Money::class)
                ->and($refundable->getAmount())->toBe(5000);
        });
    });
});
