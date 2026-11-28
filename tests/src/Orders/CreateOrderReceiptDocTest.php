<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Docs\Data\DocType;
use AIArmada\Docs\Models\Doc;
use AIArmada\Orders\Contracts\OrderDocuments;
use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Features\Documents\Actions\CreateOrderReceiptDoc;
use AIArmada\Orders\Models\Order;

it('creates a receipt document for a paid order', function (): void {
    $order = receiptDocumentOrder('receipt-test');

    $receipt = Doc::query()->findOrFail(app(CreateOrderReceiptDoc::class)->execute($order, 'txn_receipt_123', 'chip'));

    expect($receipt->doc_type)->toBe(DocType::Receipt->value)
        ->and($receipt->docable_type)->toBe($order->getMorphClass())
        ->and($receipt->docable_id)->toBe((string) $order->getKey())
        ->and(data_get($receipt->metadata, 'payment_gateway'))->toBe('chip')
        ->and(data_get($receipt->metadata, 'payment_transaction_id'))->toBe('txn_receipt_123')
        ->and(data_get($receipt->metadata, 'generated_by'))->toBe(CreateOrderReceiptDoc::class);
});

it('returns the existing receipt document when one already exists', function (): void {
    $order = receiptDocumentOrder('receipt-existing');

    $firstReceipt = app(CreateOrderReceiptDoc::class)->execute($order, 'txn_receipt_abc', 'chip');
    $secondReceipt = app(CreateOrderReceiptDoc::class)->execute($order->fresh(['items', 'addresses']) ?? $order, 'txn_receipt_abc', 'chip');

    expect($secondReceipt)->toBe($firstReceipt)
        ->and(Doc::query()
            ->where('docable_type', $order->getMorphClass())
            ->where('docable_id', $order->getKey())
            ->where('doc_type', DocType::Receipt->value)
            ->count())->toBe(1);
});

function receiptDocumentOrder(string $suffix): Order
{
    $order = Order::query()->create([
        'order_number' => 'ORD-RECEIPT-' . $suffix,
        'subtotal' => 9700,
        'discount_total' => 0,
        'shipping_total' => 0,
        'tax_total' => 0,
        'grand_total' => 9700,
        'currency' => 'MYR',
        'paid_at' => now(),
    ]);

    $order->payments()->create([
        'gateway' => 'chip',
        'transaction_id' => 'paid-receipt-' . $suffix,
        'amount' => $order->grand_total,
        'currency' => $order->currency,
        'status' => PaymentStatus::Completed,
        'paid_at' => now(),
    ]);

    $order->items()->create([
        'name' => 'Receipt Product',
        'sku' => 'receipt-product-' . $suffix,
        'quantity' => 1,
        'unit_price' => 9700,
        'discount_amount' => 0,
        'tax_amount' => 0,
        'currency' => 'MYR',
    ]);

    $address = Address::create([
        'line1' => '123 Receipt Street',
        'city' => 'Kuala Lumpur',
        'postcode' => '50000',
        'country' => 'MY',
        'metadata' => [
            Order::ADDRESS_CONTACT_METADATA_KEY => [
                'first_name' => 'Receipt',
                'last_name' => 'Customer',
                'email' => 'receipt+' . $suffix . '@example.com',
                'phone' => '0123456789',
            ],
        ],
    ]);
    $order->attachAddress($address, type: 'billing', isPrimary: true);

    return $order->fresh(['items', 'addresses']) ?? $order;
}

it('refuses to issue paid documents for an order with an outstanding balance', function (): void {
    $order = Order::factory()->create([
        'subtotal' => 1000,
        'grand_total' => 1000,
        'currency' => 'MYR',
        'paid_at' => null,
    ]);

    $documents = app(OrderDocuments::class);

    foreach (['invoice', 'receipt'] as $type) {
        expect(fn () => $documents->issue((string) $order->getKey(), $type, 'unsettled', 'chip'))
            ->toThrow(DomainException::class, 'full payment settlement');
    }

    expect(Doc::query()->where('docable_id', $order->getKey())->exists())->toBeFalse();
});

it('uses the injected document contract for the receipt identity lookup', function (): void {
    $order = receiptDocumentOrder('injected-contract');
    $service = Mockery::mock(DocServiceInterface::class);
    $service->shouldReceive('findForSubject')
        ->once()
        ->with($order->getMorphClass(), (string) $order->getKey(), DocType::Receipt->value)
        ->andReturn('existing-receipt');
    $service->shouldNotReceive('create');

    expect((new CreateOrderReceiptDoc($service))->execute($order, 'txn_receipt', 'chip'))->toBe('existing-receipt');
});
