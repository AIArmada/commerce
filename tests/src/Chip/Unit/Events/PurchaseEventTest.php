<?php

declare(strict_types=1);

use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Enums\WebhookEventType;
use AIArmada\Chip\Events\PurchaseHold;
use AIArmada\Chip\Events\PurchasePaid;

describe('PurchaseEvent base class', function (): void {
    function createPurchasePayload(array $overrides = []): array
    {
        $defaults = [
            'id' => 'purch_test123',
            'status' => 'paid',
            'type' => 'purchase',
            'created_on' => time(),
            'updated_on' => time(),
            'currency' => 'MYR',
            'reference' => 'REF-123',
            'client_id' => 'client_abc123',
            'client' => [
                'email' => 'test@example.com',
                'full_name' => 'Test User',
            ],
            'purchase' => [
                'total' => 10000,
                'currency' => 'MYR',
                'products' => [['name' => 'Test Product', 'price' => 10000, 'quantity' => 1]],
                'metadata' => ['order_id' => 'ord-123'],
            ],
            'transaction_data' => [
                'payment_method' => 'fpx',
                'attempts' => [],
            ],
            'recurring_token' => 'token_xyz789',
            'is_test' => true,
            'payment' => [
                'amount' => 10000,
                'currency' => 'MYR',
                'net_amount' => 9900,
                'fee_amount' => 100,
            ],
        ];

        return array_replace_recursive($defaults, $overrides);
    }

    it('can create PurchasePaid from payload', function (): void {
        $payload = createPurchasePayload();

        $event = PurchasePaid::fromPayload($payload);

        expect($event)->toBeInstanceOf(PurchasePaid::class)
            ->and($event->purchase)->toBeInstanceOf(PurchaseData::class)
            ->and($event->payload)->toBe($payload)
            ->and($event->eventType())->toBe(WebhookEventType::PurchasePaid);
    });

    it('exposes purchase identifiers, amount, and currency from the payload', function (): void {
        $payload = createPurchasePayload([
            'id' => 'purch_abc123',
            'reference' => 'MY-REF-456',
            'client_id' => 'client_xyz',
            'purchase' => [
                'total' => 15000,
                'currency' => 'USD',
                'products' => [],
            ],
        ]);
        $purchaseData = PurchaseData::from($payload);
        $event = new PurchasePaid($purchaseData, $payload);

        expect($event->getReference())->toBe('MY-REF-456')
            ->and($event->getPurchaseId())->toBe('purch_abc123')
            ->and($event->getClientId())->toBe('client_xyz')
            ->and($event->getAmount())->toBe(15000)
            ->and($event->getCurrency())->toBe('USD');
    });

    it('provides correct getStatus', function (): void {
        $payload = createPurchasePayload(['status' => 'hold']);
        $purchaseData = PurchaseData::from($payload);
        $event = new PurchaseHold($purchaseData, $payload);

        expect($event->getStatus())->toBe('hold');
    });

    it('exposes customer email and name from the client payload', function (): void {
        $payload = createPurchasePayload([
            'client' => ['email' => 'customer@example.com', 'full_name' => 'Jane Doe'],
        ]);
        $purchaseData = PurchaseData::from($payload);
        $event = new PurchasePaid($purchaseData, $payload);

        expect($event->getCustomerEmail())->toBe('customer@example.com')
            ->and($event->getCustomerName())->toBe('Jane Doe');
    });

    it('exposes the recurring token and detects its absence', function (): void {
        $payload = createPurchasePayload(['recurring_token' => 'rt_xyz123']);
        $purchaseData = PurchaseData::from($payload);
        $event = new PurchasePaid($purchaseData, $payload);

        expect($event->hasRecurringToken())->toBeTrue()
            ->and($event->getRecurringToken())->toBe('rt_xyz123');

        $payloadNoToken = createPurchasePayload(['recurring_token' => null]);
        $purchaseDataNoToken = PurchaseData::from($payloadNoToken);
        $event2 = new PurchasePaid($purchaseDataNoToken, $payloadNoToken);

        expect($event2->hasRecurringToken())->toBeFalse();
    });

    it('correctly checks isTest', function (): void {
        $payload = createPurchasePayload(['is_test' => true]);
        $purchaseData = PurchaseData::from($payload);
        $event = new PurchasePaid($purchaseData, $payload);

        expect($event->isTest())->toBeTrue();

        $payloadLive = createPurchasePayload(['is_test' => false]);
        $purchaseDataLive = PurchaseData::from($payloadLive);
        $event2 = new PurchasePaid($purchaseDataLive, $payloadLive);

        expect($event2->isTest())->toBeFalse();
    });

    it('provides correct getPaymentMethod', function (): void {
        $payload = createPurchasePayload([
            'transaction_data' => ['payment_method' => 'ewallet', 'attempts' => []],
        ]);
        $purchaseData = PurchaseData::from($payload);
        $event = new PurchasePaid($purchaseData, $payload);

        expect($event->getPaymentMethod())->toBe('ewallet');
    });

    it('exposes metadata and returns the default for a missing key', function (): void {
        $payload = createPurchasePayload([
            'purchase' => [
                'total' => 10000,
                'currency' => 'MYR',
                'products' => [],
                'metadata' => ['order_id' => 'ord-456', 'cart_id' => 'cart-789'],
            ],
        ]);
        $purchaseData = PurchaseData::from($payload);
        $event = new PurchasePaid($purchaseData, $payload);

        $metadata = $event->getMetadata();
        expect($metadata)->toBeArray()
            ->and($metadata['order_id'])->toBe('ord-456')
            ->and($metadata['cart_id'])->toBe('cart-789');
        expect($event->getMetadataValue('order_id'))->toBe('ord-456');
        expect($event->getMetadataValue('non_existent', 'default'))->toBe('default');
    });

});

describe('PurchasePaid specific methods', function (): void {
    it('returns net amount from payment', function (): void {
        $payload = [
            'id' => 'purch_test',
            'status' => 'paid',
            'type' => 'purchase',
            'created_on' => time(),
            'updated_on' => time(),
            'purchase' => [
                'total' => 10000,
                'currency' => 'MYR',
                'products' => [['name' => 'Test', 'price' => 10000, 'quantity' => 1]],
            ],
            'is_test' => true,
            'payment' => [
                'amount' => 10000,
                'net_amount' => 9800,
                'fee_amount' => 200,
                'currency' => 'MYR',
            ],
        ];

        $event = PurchasePaid::fromPayload($payload);
        expect($event->getNetAmount())->toBe(9800);
        expect($event->getFeeAmount())->toBe(200);
    });

    it('returns fallback amount when no payment', function (): void {
        $payload = [
            'id' => 'purch_test',
            'status' => 'paid',
            'type' => 'purchase',
            'created_on' => time(),
            'updated_on' => time(),
            'purchase' => [
                'total' => 10000,
                'currency' => 'MYR',
                'products' => [['name' => 'Test', 'price' => 10000, 'quantity' => 1]],
            ],
            'is_test' => true,
        ];

        $event = PurchasePaid::fromPayload($payload);
        expect($event->getNetAmount())->toBe(10000);
        expect($event->getFeeAmount())->toBe(0);
    });
});

describe('PurchaseEvent edge cases', function (): void {
    it('handles omitted client, transaction data, and metadata gracefully', function (): void {
        $payload = [
            'id' => 'purch_test',
            'status' => 'paid',
            'type' => 'purchase',
            'created_on' => time(),
            'updated_on' => time(),
            'purchase' => [
                'total' => 10000,
                'currency' => 'MYR',
                'products' => [['name' => 'Test', 'price' => 10000, 'quantity' => 1]],
            ],
            'is_test' => true,
        ];

        $event = PurchasePaid::fromPayload($payload);
        expect($event->getCustomerEmail())->toBeNull()
            ->and($event->getCustomerName())->toBeNull()
            ->and($event->getPaymentMethod())->toBe('')
            ->and($event->getMetadata())->toBeNull();
    });
});
