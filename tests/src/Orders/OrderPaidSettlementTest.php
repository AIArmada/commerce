<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Data\DocType;
use AIArmada\Docs\Models\Doc;
use AIArmada\Orders\Contracts\OrderDocuments;
use AIArmada\Orders\EntryPoints\Listeners\CreateInvoiceForPaidOrder;
use AIArmada\Orders\EntryPoints\Listeners\SendPaymentConfirmation;
use AIArmada\Orders\Events\OrderPaid;
use AIArmada\Orders\Events\OrderPaymentSideEffectsRequired;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrder;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Notifications\PaymentConfirmationNotification;
use AIArmada\Orders\OrdersServiceProvider;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    config()->set('orders.owner.enabled', false);
    config()->set('orders.notifications.payment_confirmation.enabled', false);
    config()->set('orders.integrations.docs.enabled', false);
});

function settlementOrder(string $number = 'ORD-SETTLE'): Order
{
    return app(CreateOrder::class)->execute(
        [
            'order_number' => $number . '-' . uniqid(),
            'subtotal' => 10000,
            'shipping_total' => 0,
            'tax_total' => 0,
            'discount_total' => 0,
            'grand_total' => 10000,
            'currency' => 'MYR',
        ],
        [[
            'name' => 'Settlement Item',
            'quantity' => 1,
            'unit_price' => 10000,
            'tax_amount' => 0,
            'sku' => 'SETTLE-1',
        ]],
    );
}

it('does not use a queued partial payment event once a later payment settles the order', function (): void {
    config()->set('orders.integrations.docs.enabled', true);
    app()->register(OrdersServiceProvider::class);

    $order = settlementOrder('ORD-SETTLE-PARTIAL');

    app(RegisterOrderPayment::class)->execute($order, 'txn-partial', 'chip', 4000);

    expect(Doc::query()->where('docable_id', $order->getKey())->where('doc_type', DocType::Invoice->value)->exists())->toBeFalse();

    $documents = Mockery::mock(OrderDocuments::class);
    $documents->shouldNotReceive('issue');

    (new CreateInvoiceForPaidOrder($documents))->handle(new OrderPaymentSideEffectsRequired(new OrderPaid(
        $order->fresh(),
        'txn-partial',
        'chip',
        4000,
        now()->toIso8601String(),
        settled: false,
    )));

    app(RegisterOrderPayment::class)->execute($order, 'txn-settlement', 'chip', 6000);

    $invoice = Doc::query()
        ->where('docable_id', $order->getKey())
        ->where('doc_type', DocType::Invoice->value)
        ->firstOrFail();

    expect($invoice->metadata['payment_transaction_id'] ?? null)->toBe('txn-settlement');
});

it('refuses a marked partial event even when the live order is already settled', function (): void {
    config()->set('orders.integrations.docs.enabled', true);

    $order = settlementOrder('ORD-SETTLE-LIVE');
    app(RegisterOrderPayment::class)->execute($order, 'txn-live-settlement', 'chip', 10000);

    $documents = Mockery::mock(OrderDocuments::class);
    $documents->shouldNotReceive('issue');

    (new CreateInvoiceForPaidOrder($documents))->handle(new OrderPaymentSideEffectsRequired(new OrderPaid(
        $order->fresh(),
        'txn-earlier',
        'chip',
        4000,
        now()->toIso8601String(),
        settled: false,
    )));
});

it('marks a payment confirmation only after delivery succeeds and retries after failure', function (): void {
    config()->set('orders.owner.enabled', true);
    config()->set('orders.owner.include_global', false);
    config()->set('orders.owner.auto_assign_on_create', true);
    config()->set('orders.notifications.payment_confirmation.enabled', true);

    $owner = User::factory()->create();
    $order = OwnerContext::withOwner($owner, function (): Order {
        $order = Order::factory()->paid()->create();

        $address = Address::create([
            'line1' => '123 Billing Street',
            'city' => 'Kuala Lumpur',
            'postcode' => '50000',
            'country_code' => 'MY',
            'metadata' => [
                Order::ADDRESS_CONTACT_METADATA_KEY => [
                    'first_name' => 'Billing',
                    'last_name' => 'Customer',
                    'email' => 'billing@example.com',
                ],
            ],
        ]);
        $order->attachAddress($address, type: 'billing', isPrimary: true);

        return $order;
    });

    $event = new OrderPaid($order, 'txn-notify-retry', 'chip', (int) $order->grand_total, now()->toIso8601String(), settled: true);
    expect($event->owner_type)->toBe($owner->getMorphClass())
        ->and($order->routeNotificationForMail(new PaymentConfirmationNotification($order, 'txn-notify-retry', 'chip')))->toBe(['billing@example.com' => 'Billing Customer']);
    Notification::shouldReceive('sendNow')->once()->ordered()->andThrow(new RuntimeException('smtp unavailable'));
    Notification::shouldReceive('sendNow')->once()->ordered()->andReturnNull();

    expect(fn (): mixed => app(SendPaymentConfirmation::class)->handle(new OrderPaymentSideEffectsRequired($event)))
        ->toThrow(RuntimeException::class, 'smtp unavailable');

    app(SendPaymentConfirmation::class)->handle(new OrderPaymentSideEffectsRequired($event));
    app(SendPaymentConfirmation::class)->handle(new OrderPaymentSideEffectsRequired($event));
});
