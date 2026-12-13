<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Docs\Data\DocType;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Paid;
use AIArmada\Orders\Contracts\OrderDocuments;
use AIArmada\Orders\EntryPoints\Listeners\CreateInvoiceForPaidOrder;
use AIArmada\Orders\Events\OrderPaid;
use AIArmada\Orders\Events\OrderPaymentSideEffectsRequired;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrder;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\OrdersServiceProvider;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;

describe('Orders ↔ Docs Integration', function (): void {
    beforeEach(function (): void {
        config()->set('orders.notifications.payment_confirmation.enabled', false);
    });

    it('creates a paid invoice document when an order is paid', function (): void {
        config()->set('orders.integrations.docs.enabled', true);
        config()->set('orders.owner.enabled', false);

        app()->register(OrdersServiceProvider::class);

        $dispatcher = app(Dispatcher::class);
        expect($dispatcher->hasListeners(OrderPaid::class))->toBeTrue();
        $eventFired = false;
        $dispatcher->listen(OrderPaid::class, function () use (&$eventFired): void {
            $eventFired = true;
        });

        expect(interface_exists(DocServiceInterface::class))->toBeTrue();

        $order = app(CreateOrder::class)->execute(
            [
                'order_number' => 'ORD-DOCS-' . uniqid(),
                'subtotal' => 20000,
                'shipping_total' => 1500,
                'tax_total' => 1200,
                'discount_total' => 0,
                'grand_total' => 22700,
                'currency' => 'MYR',
            ],
            [
                [
                    'name' => 'Invoice Widget',
                    'quantity' => 2,
                    'unit_price' => 10000,
                    'tax_amount' => 400,
                    'sku' => 'INV-WIDGET-001',
                ],
            ],
            [
                'first_name' => 'Invoice',
                'last_name' => 'Customer',
                'line1' => '123 Invoice Street',
                'city' => 'Kuala Lumpur',
                'postcode' => '50000',
                'country' => 'MY',
                'email' => 'invoice@example.com',
            ],
        );

        app(RegisterOrderPayment::class)->execute($order, 'txn_docs_123', 'stripe', 22700);

        expect($eventFired)->toBeTrue();

        $order->refresh();
        expect($order->paid_at)->not->toBeNull();

        $doc = Doc::query()
            ->where('docable_type', $order->getMorphClass())
            ->where('docable_id', $order->getKey())
            ->where('doc_type', DocType::Invoice->value)
            ->first();

        expect($doc)->not->toBeNull();
        expect($doc->status->equals(Paid::class))->toBeTrue()
            ->and($doc->tax_amount_minor)->toBe(1200)
            ->and($doc->total_minor)->toBe(22700);
    });

    it('waits for full settlement before creating the paid invoice', function (): void {
        config()->set('orders.integrations.docs.enabled', true);
        config()->set('orders.owner.enabled', false);

        app()->register(OrdersServiceProvider::class);

        $order = app(CreateOrder::class)->execute(
            [
                'order_number' => 'ORD-DOCS-PARTIAL-' . uniqid(),
                'subtotal' => 22700,
                'shipping_total' => 0,
                'tax_total' => 0,
                'discount_total' => 0,
                'grand_total' => 22700,
                'currency' => 'MYR',
            ],
            [
                [
                    'name' => 'Partial Invoice Widget',
                    'quantity' => 1,
                    'unit_price' => 22700,
                    'tax_amount' => 0,
                    'sku' => 'INV-PARTIAL-001',
                ],
            ],
        );

        $invoiceQuery = fn (): Builder => Doc::query()
            ->where('docable_type', $order->getMorphClass())
            ->where('docable_id', $order->getKey())
            ->where('doc_type', DocType::Invoice->value);

        app(RegisterOrderPayment::class)->execute($order, 'txn_docs_partial_1', 'stripe', 20000);

        $order->refresh();

        expect($order->paid_at)->toBeNull()
            ->and($order->isFullyPaid())->toBeFalse()
            ->and($invoiceQuery()->exists())->toBeFalse();

        app(RegisterOrderPayment::class)->execute($order, 'txn_docs_partial_2', 'stripe', 2700);

        $order->refresh();

        expect($order->paid_at)->not->toBeNull()
            ->and($order->isFullyPaid())->toBeTrue()
            ->and($invoiceQuery()->exists())->toBeTrue();
    });

    it('does not create a document when docs integration is disabled', function (): void {
        config()->set('orders.integrations.docs.enabled', false);
        config()->set('orders.owner.enabled', false);

        app()->register(OrdersServiceProvider::class);

        $order = app(CreateOrder::class)->execute(
            [
                'order_number' => 'ORD-NODOCS-' . uniqid(),
                'subtotal' => 10000,
                'shipping_total' => 0,
                'tax_total' => 0,
                'discount_total' => 0,
                'grand_total' => 10000,
                'currency' => 'MYR',
            ],
            [
                [
                    'name' => 'No Docs Item',
                    'quantity' => 1,
                    'unit_price' => 10000,
                    'tax_amount' => 0,
                    'sku' => 'NO-DOCS-001',
                ],
            ],
        );

        app(RegisterOrderPayment::class)->execute($order, 'txn_docs_456', 'stripe', 10000);

        $exists = Doc::query()
            ->where('docable_type', $order->getMorphClass())
            ->where('docable_id', $order->getKey())
            ->where('doc_type', DocType::Invoice->value)
            ->exists();

        expect($exists)->toBeFalse();
    });
});

it('does not issue an invoice when the event order no longer matches its owner tuple', function (): void {
    config()->set('orders.integrations.docs.enabled', true);
    config()->set('orders.owner.enabled', true);
    config()->set('orders.owner.include_global', false);
    config()->set('orders.owner.auto_assign_on_create', true);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $order = OwnerContext::withOwner($owner, fn (): Order => Order::factory()->paid()->create());
    $otherOrder = OwnerContext::withOwner($other, fn (): Order => Order::factory()->paid()->create());
    $event = new OrderPaid($order, 'txn_owner', 'chip', (int) $order->grand_total, now()->toIso8601String(), settled: true);
    $event->order = $otherOrder;

    $documents = Mockery::mock(OrderDocuments::class);
    $documents->shouldNotReceive('issue');

    (new CreateInvoiceForPaidOrder($documents))->handle(new OrderPaymentSideEffectsRequired($event));
});

it('does not issue an invoice for an order deleted after the event was created', function (): void {
    config()->set('orders.integrations.docs.enabled', true);
    config()->set('orders.owner.enabled', false);

    $order = Order::factory()->create();
    $event = new OrderPaid($order, 'txn_deleted', 'chip', (int) $order->grand_total, now()->toIso8601String(), settled: true);
    $payload = serialize(new OrderPaymentSideEffectsRequired($event));
    $order->delete();

    $documents = Mockery::mock(OrderDocuments::class);
    $documents->shouldNotReceive('issue');

    (new CreateInvoiceForPaidOrder($documents))->handle(unserialize($payload));
});
