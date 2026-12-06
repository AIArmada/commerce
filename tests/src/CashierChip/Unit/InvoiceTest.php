<?php

declare(strict_types=1);

use AIArmada\CashierChip\Invoice\Invoice;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use Illuminate\Support\Collection;

uses(CashierChipTestCase::class);

describe('Invoice', function (): void {
    it('exposes paid purchase identity and status', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'paid']);
        $invoice = new Invoice($user, $purchase);

        $this->assertEquals('pur_123', $invoice->id());

        $this->assertEquals('pur_123', $invoice->number());

        $this->assertSame($purchase, $invoice->asChipPurchase());

        $this->assertEquals('paid', $invoice->status());

        $this->assertTrue($invoice->isPaid());
        $this->assertTrue($invoice->paid());

        $this->assertFalse($invoice->isOpen());
    });

    it('can get number', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'paid', 'reference' => 'INV-001']);
        $invoice = new Invoice($user, $purchase);

        $this->assertEquals('INV-001', $invoice->number());
    });

    it('currency', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from([
            'id' => 'pur_123',
            'status' => 'paid',
            'payment' => ['currency' => 'MYR'],
        ]);
        $invoice = new Invoice($user, $purchase);

        $this->assertEquals('MYR', $invoice->currency());
    });

    it('exposes paid invoice monetary totals and defaults', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'paid']);
        $invoice = new Invoice($user, $purchase);

        $this->assertIsInt($invoice->rawTotal());

        $this->assertIsString($invoice->total());

        $this->assertIsString($invoice->subtotal());

        $this->assertFalse($invoice->hasTax());

        $this->assertIsString($invoice->tax());

        $this->assertFalse($invoice->hasDiscount());

        $this->assertIsString($invoice->discount());

        $this->assertEquals(0, $invoice->rawAmountDue());

        $this->assertIsString($invoice->amountPaid());
    });

    it('invoice items', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from([
            'id' => 'pur_123',
            'status' => 'paid',
            'purchase' => [
                'products' => [
                    ['name' => 'Product 1', 'price' => 10.00, 'quantity' => 1],
                ],
            ],
        ]);
        $invoice = new Invoice($user, $purchase);

        $items = $invoice->invoiceItems();

        $this->assertInstanceOf(Collection::class, $items);
    });

    it('serializes the paid invoice consistently', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'paid']);
        $invoice = new Invoice($user, $purchase);

        $this->assertIsArray($invoice->toArray());

        $this->assertJson($invoice->toJson());

        $this->assertSame($invoice->toArray(), $invoice->jsonSerialize());
        $this->assertSame($invoice->toArray(), json_decode($invoice->toJson(), true, 512, JSON_THROW_ON_ERROR));
    });

    it('exposes pending invoice status and amounts', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'pending_execute']);
        $invoice = new Invoice($user, $purchase);

        $this->assertFalse($invoice->isPaid());

        $this->assertTrue($invoice->isOpen());
        $this->assertTrue($invoice->open());

        $this->assertIsString($invoice->amountDue());

        $this->assertEquals(0, $invoice->rawAmountPaid());
    });

    it('is draft', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'created']);
        $invoice = new Invoice($user, $purchase);

        $this->assertTrue($invoice->isDraft());
    });

    it('is voided', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'cancelled']);
        $invoice = new Invoice($user, $purchase);

        $this->assertTrue($invoice->voided());
        $this->assertTrue($invoice->isVoid());
    });

    it('is uncollectible', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'error']);
        $invoice = new Invoice($user, $purchase);

        $this->assertTrue($invoice->isUncollectible());
    });

    it('is uncollectible when expired', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'expired']);
        $invoice = new Invoice($user, $purchase);

        $this->assertTrue($invoice->isUncollectible());
    });

    it('checkout url', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        $purchase = PurchaseData::from([
            'id' => 'pur_123',
            'status' => 'pending_execute',
            'checkout_url' => 'https://example.com/checkout',
        ]);
        $invoice = new Invoice($user, $purchase);

        $this->assertEquals('https://example.com/checkout', $invoice->checkoutUrl());
    });

    it('customer name', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123', 'name' => 'John Doe']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'paid']);
        $invoice = new Invoice($user, $purchase);

        $this->assertEquals('John Doe', $invoice->customerName());
    });

    it('customer email', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123', 'email' => 'john@example.com']);
        $purchase = PurchaseData::from(['id' => 'pur_123', 'status' => 'paid']);
        $invoice = new Invoice($user, $purchase);

        $this->assertEquals('john@example.com', $invoice->customerEmail());
    });
});
