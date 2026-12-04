<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Checkout\EntryPoints\Jobs\GenerateCheckoutDocumentsJob;
use AIArmada\Checkout\Events\DocumentsDispatched;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Steps\DispatchDocumentGenerationStep;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Docs\Data\DocData;
use AIArmada\Docs\Data\DocType;
use AIArmada\Docs\Models\Doc;
use AIArmada\Orders\Contracts\OrderDocuments;
use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Models\Order;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;

describe('DocumentsDispatched event', function (): void {
    it('routes invoice and receipt creation through the order document actions', function (): void {
        config()->set('orders.owner.enabled', false);
        config()->set('docs.owner.enabled', false);

        $createdDocumentTypes = [];
        $docService = mock(DocServiceInterface::class);
        $docService->shouldReceive('findForSubject')->twice()->andReturnNull();
        $docService->shouldReceive('create')
            ->twice()
            ->withArgs(function (DocData $data) use (&$createdDocumentTypes): bool {
                $createdDocumentTypes[] = $data->docType;

                return in_array($data->docType, [DocType::Invoice->value, DocType::Receipt->value], true);
            })
            ->andReturn('test-document-id');
        app()->instance(DocServiceInterface::class, $docService);

        $order = checkoutDocumentGenerationOrder('action-routing');
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-docs-action-routing',
            'order_id' => $order->id,
            'payment_id' => 'pay_checkout_docs_routing',
            'selected_payment_gateway' => 'chip',
            'payment_data' => [
                'transaction_id' => 'txn_checkout_docs_routing',
                'gateway' => 'chip',
            ],
        ]);

        (new GenerateCheckoutDocumentsJob(
            sessionId: $session->id,
            orderId: $order->id,
            documentTypes: ['invoice', 'receipt'],
            ownerIsGlobal: true,
        ))->handle();

        expect($createdDocumentTypes)->toBe([
            DocType::Invoice->value,
            DocType::Receipt->value,
        ]);
    });

    it('skips document dispatch when checkout document generation remains at its defaults', function (): void {
        Bus::fake();

        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-docs-defaults',
            'order_id' => '11111111-1111-4111-8111-000000000001',
            'selected_payment_gateway' => 'chip',
        ]);

        $step = app(DispatchDocumentGenerationStep::class);
        $result = $step->handle($session);

        Bus::assertNothingDispatched();

        expect($result->isSuccessful())->toBeTrue()
            ->and($result->status->value)->toBe('skipped')
            ->and($result->data)->toMatchArray([])
            ->and($result->message)->toBe('No documents configured for generation');
    });

    it('fires after dispatching document generation', function (): void {
        Event::fake([DocumentsDispatched::class]);
        Bus::fake();

        config()->set('checkout.documents.generate_invoice', true);
        config()->set('checkout.documents.generate_receipt', false);
        config()->set('checkout.documents.queue', 'documents');

        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-docs-1',
            'order_id' => '11111111-1111-4111-8111-000000000002',
            'selected_payment_gateway' => 'chip',
        ]);

        $step = app(DispatchDocumentGenerationStep::class);
        $step->handle($session);

        Bus::assertDispatched(GenerateCheckoutDocumentsJob::class, function (GenerateCheckoutDocumentsJob $job) use ($session): bool {
            return $job->orderId === $session->order_id
                && $job->sessionId === $session->id
                && $job->documentTypes === ['invoice']
                && $job->ownerType === null
                && $job->ownerId === null
                && $job->ownerIsGlobal === true
                && $job->afterCommit === true;
        });

        Event::assertDispatched(DocumentsDispatched::class, function (DocumentsDispatched $event) use ($session): bool {
            return $event->orderId === $session->order_id
                && $event->session->is($session)
                && $event->documents === ['invoice']
                && $event->queue === 'documents';
        });
    });

    it('discards document dispatch events when checkout rolls back', function (): void {
        Event::fake([DocumentsDispatched::class]);
        Bus::fake();

        config()->set('checkout.documents.generate_invoice', true);

        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-docs-rollback',
            'order_id' => '11111111-1111-4111-8111-000000000003',
        ]);

        $connection = $session->getConnection();
        $connection->beginTransaction();

        try {
            app(DispatchDocumentGenerationStep::class)->handle($session);

            Event::assertNotDispatched(DocumentsDispatched::class);
        } finally {
            $connection->rollBack();
        }

        Event::assertNotDispatched(DocumentsDispatched::class);
    });

    it('does not use a globally visible checkout session from a tenant job', function (): void {
        config()->set('checkout.owner.enabled', true);
        config()->set('checkout.owner.include_global', true);
        config()->set('checkout.owner.auto_assign_on_create', false);
        config()->set('orders.owner.enabled', false);

        $owner = User::factory()->create();
        $order = OwnerContext::withOwner(null, fn (): Order => checkoutDocumentGenerationOrder('global-session'));
        $session = OwnerContext::withOwner(null, fn (): CheckoutSession => CheckoutSession::forceCreate([
            'cart_id' => 'cart-docs-global-session',
            'order_id' => $order->id,
            'payment_id' => 'pay_global_session',
            'selected_payment_gateway' => 'chip',
        ]));

        $documents = mock(OrderDocuments::class);
        $documents->shouldNotReceive('issue');
        app()->instance(OrderDocuments::class, $documents);

        (new GenerateCheckoutDocumentsJob(
            sessionId: $session->id,
            orderId: $order->id,
            documentTypes: ['invoice', 'receipt'],
            ownerType: $owner->getMorphClass(),
            ownerId: $owner->getKey(),
        ))->handle();
    });

    it('does not issue paid documents before checkout payment settlement', function (): void {
        config()->set('orders.owner.enabled', false);

        $order = Order::factory()->create(['grand_total' => 1000, 'paid_at' => null]);
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-unsettled-documents',
            'order_id' => $order->id,
        ]);

        $documents = mock(OrderDocuments::class);
        $documents->shouldNotReceive('issue');
        app()->instance(OrderDocuments::class, $documents);

        (new GenerateCheckoutDocumentsJob(
            sessionId: $session->id,
            orderId: $order->id,
            documentTypes: ['invoice', 'receipt'],
            ownerIsGlobal: true,
        ))->handle();
    });

    it('generates configured documents when the dispatched job runs', function (): void {
        config()->set('docs.owner.enabled', false);
        config()->set('orders.owner.enabled', false);
        config()->set('orders.integrations.docs.generate_pdf', false);

        $order = checkoutDocumentGenerationOrder('job-runs');

        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-docs-job',
            'order_id' => $order->id,
            'payment_id' => 'pay_checkout_docs',
            'selected_payment_gateway' => 'chip',
            'payment_data' => [
                'transaction_id' => 'txn_checkout_docs',
                'gateway' => 'chip',
            ],
        ]);

        (new GenerateCheckoutDocumentsJob(
            sessionId: $session->id,
            orderId: $order->id,
            documentTypes: ['invoice', 'receipt'],
            ownerIsGlobal: true,
        ))->handle();

        $invoice = Doc::query()
            ->where('docable_type', $order->getMorphClass())
            ->where('docable_id', $order->getKey())
            ->where('doc_type', DocType::Invoice->value)
            ->first();

        $receipt = Doc::query()
            ->where('docable_type', $order->getMorphClass())
            ->where('docable_id', $order->getKey())
            ->where('doc_type', DocType::Receipt->value)
            ->first();

        expect($invoice)->not->toBeNull()
            ->and($receipt)->not->toBeNull()
            ->and(data_get($invoice?->metadata, 'payment_gateway'))->toBe('chip')
            ->and(data_get($receipt?->metadata, 'payment_transaction_id'))->toBe('txn_checkout_docs');
    });
});

function checkoutDocumentGenerationOrder(string $suffix): Order
{
    $order = Order::query()->create([
        'order_number' => 'ORD-CHECKOUT-DOCS-' . $suffix,
        'subtotal' => 12000,
        'discount_total' => 1000,
        'shipping_total' => 500,
        'tax_total' => 600,
        'grand_total' => 12100,
        'currency' => 'MYR',
        'paid_at' => now(),
    ]);

    $order->payments()->create([
        'gateway' => 'chip',
        'transaction_id' => 'paid-checkout-' . $suffix,
        'amount' => $order->grand_total,
        'currency' => $order->currency,
        'status' => PaymentStatus::Completed,
        'paid_at' => now(),
    ]);

    $order->items()->create([
        'name' => 'Checkout Document Product',
        'sku' => 'checkout-doc-product-' . $suffix,
        'quantity' => 1,
        'unit_price' => 12000,
        'discount_amount' => 1000,
        'tax_amount' => 600,
        'currency' => 'MYR',
    ]);

    $address = Address::create([
        'line1' => '123 Checkout Street',
        'city' => 'Kuala Lumpur',
        'postcode' => '50000',
        'country_code' => 'MY',
        'country' => 'MY',
        'metadata' => [
            Order::ADDRESS_CONTACT_METADATA_KEY => [
                'first_name' => 'Checkout',
                'last_name' => 'Customer',
                'email' => 'checkout-docs+' . $suffix . '@example.com',
                'phone' => '0123456789',
            ],
        ],
    ]);
    $order->attachAddress($address, type: 'billing', isPrimary: true);

    return $order->fresh(['items', 'addresses']) ?? $order;
}
