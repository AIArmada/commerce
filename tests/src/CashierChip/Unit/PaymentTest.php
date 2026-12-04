<?php

declare(strict_types=1);

use AIArmada\CashierChip\Exceptions\IncompletePayment;
use AIArmada\CashierChip\Payment\Payment;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;

uses(CashierChipTestCase::class);

describe('Payment', function (): void {
    it('exposes successful payment details and validates the payment', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'paid']);
        $payment = new Payment($purchase);

        $payment->validate();

        expect($payment->id())->toBe('pur_123')
            ->and($payment->status())->toBe('paid')
            ->and($payment->isSucceeded())->toBeTrue()
            ->and($payment->asChipPurchase())->toBe($purchase)
            ->and($payment->capture())->toBe($payment)
            ->and($payment->cancel())->toBe($payment)
            ->and($payment->status())->toBe('paid');
    });

    it('identifies pending execution as processing', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'pending_execute']);
        $payment = new Payment($purchase);

        $this->assertTrue($payment->isPending());
        $this->assertTrue($payment->isProcessing());
    });

    it('overdue purchase remains pending and not expired', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'overdue']);
        $payment = new Payment($purchase);

        $this->assertTrue($payment->isPending());
        $this->assertFalse($payment->isExpired());
    });

    it('is expired', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'expired']);
        $payment = new Payment($purchase);

        $this->assertTrue($payment->isExpired());
    });

    it('is failed', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'error']);
        $payment = new Payment($purchase);

        $this->assertTrue($payment->isFailed());
    });

    it('is cancelled', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'cancelled']);
        $payment = new Payment($purchase);

        $this->assertTrue($payment->isCancelled());
        $this->assertSame($payment, $payment->cancel());
        $this->assertSame('cancelled', $payment->status());
    });

    it('released purchase is cancelled', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'released']);
        $payment = new Payment($purchase);

        $this->assertTrue($payment->isCancelled());
    });

    it('is refunded', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'refunded']);
        $payment = new Payment($purchase);

        $this->assertTrue($payment->isRefunded());
    });

    it('dynamic property access', function (): void {
        $purchase = PurchaseData::from([
            'id' => 'pur_123',
            'status' => 'paid',
            'reference' => 'REF-001',
            'metadata' => ['key' => 'value'],
        ]);
        $payment = new Payment($purchase);

        $this->assertEquals('pur_123', $payment->id);
        $this->assertEquals('paid', $payment->status);
        $this->assertEquals('REF-001', $payment->reference);
    });

    it('requires redirect', function (): void {
        $purchase = PurchaseData::from([
            'id' => 'pur_123',
            'status' => 'created',
            'checkout_url' => 'https://chip.example.com/checkout/pur_123',
        ]);
        $payment = new Payment($purchase);

        $this->assertTrue($payment->requiresRedirect());
        $this->assertSame('https://chip.example.com/checkout/pur_123', $payment->checkoutUrl());
    });

    it('requires capture for held purchase', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'hold']);
        $payment = new Payment($purchase);

        $this->assertTrue($payment->requiresCapture());
    });

    it('preauthorized purchase does not require capture', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'preauthorized']);
        $payment = new Payment($purchase);

        $this->assertFalse($payment->requiresCapture());
    });

    it('identifies a pending charge as processing', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_124', 'status' => 'pending_charge']);
        $payment = new Payment($purchase);

        $this->assertTrue($payment->isProcessing());
    });

    it('get recurring token', function (): void {
        $purchase = PurchaseData::from([
            'id' => 'pur_123',
            'status' => 'paid',
            'recurring_token' => 'tok_123',
        ]);
        $payment = new Payment($purchase);

        $this->assertEquals('tok_123', $payment->recurringToken());
    });

    it('exposes currency and integer raw amount', function (): void {
        $purchase = PurchaseData::from([
            'id' => 'pur_123',
            'status' => 'paid',
            'purchase' => ['total' => 1000, 'currency' => 'SGD'],
        ]);
        $payment = new Payment($purchase);

        expect($payment->currency())->toBe('SGD')
            ->and($payment->rawAmount())->toBe(1000);
    });

    it('set customer', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'paid']);
        $payment = new Payment($purchase);

        $payment->setCustomer($user);

        $this->assertSame($user, $payment->customer());
    });

    it('preserves purchase data in array and JSON representations', function (): void {
        $purchase = PurchaseData::from([
            'id' => 'pur_123',
            'status' => 'paid',
            'reference' => 'ref_123',
            'purchase' => ['total' => 1000, 'currency' => 'MYR'],
        ]);
        $payment = new Payment($purchase);

        $array = $payment->toArray();

        expect($array)->toBe($purchase->toArray())
            ->and($array['id'])->toBe('pur_123')
            ->and($array['reference'])->toBe('ref_123')
            ->and($array['purchase']['total'])->toBe(1000)
            ->and($payment->jsonSerialize())->toBe($array)
            ->and(json_decode($payment->toJson(), true, flags: JSON_THROW_ON_ERROR))->toEqual($array);
    });

    it('validate throws on requires redirect', function (): void {
        $purchase = PurchaseData::from([
            'id' => 'pur_123',
            'status' => 'created',
            'checkout_url' => 'https://chip.example.com/checkout',
        ]);
        $payment = new Payment($purchase);

        $payment->validate();
    })->throws(IncompletePayment::class);

    it('validate throws on failed', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'error']);
        $payment = new Payment($purchase);

        $payment->validate();
    })->throws(IncompletePayment::class);

    it('validate throws on expired', function (): void {
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'expired']);
        $payment = new Payment($purchase);

        $payment->validate();
    })->throws(IncompletePayment::class);
});
