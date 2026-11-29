<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Steps;

use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Events\DocumentsDispatched;
use AIArmada\Checkout\EntryPoints\Jobs\GenerateCheckoutDocumentsJob;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Orders\Contracts\OrderDocuments;

final class DispatchDocumentGenerationStep extends AbstractCheckoutStep
{
    public function getIdentifier(): string
    {
        return 'dispatch_documents';
    }

    public function getName(): string
    {
        return 'Dispatch Document Generation';
    }

    /**
     * @return array<string>
     */
    public function getDependencies(): array
    {
        return ['create_order'];
    }

    public function canSkip(CheckoutSession $session): bool
    {
        // Skip if docs package is not available
        if (! app()->bound(DocServiceInterface::class) || ! app()->bound(OrderDocuments::class)) {
            return true;
        }

        // Skip if no documents are configured to generate
        $generateInvoice = config('checkout.documents.generate_invoice', false);
        $generateReceipt = config('checkout.documents.generate_receipt', false);

        return ! $generateInvoice && ! $generateReceipt;
    }

    public function handle(CheckoutSession $session): StepResult
    {
        if ($session->order_id === null) {
            return $this->failed('No order ID available for document generation');
        }

        $documentsToGenerate = [];

        if (config('checkout.documents.generate_invoice', false)) {
            $documentsToGenerate[] = 'invoice';
        }

        if (config('checkout.documents.generate_receipt', false)) {
            $documentsToGenerate[] = 'receipt';
        }

        if (empty($documentsToGenerate)) {
            return $this->skipped('No documents configured for generation');
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($session->owner_type, $session->owner_id);
        $queue = config('checkout.documents.queue', 'default');

        GenerateCheckoutDocumentsJob::dispatch(
            sessionId: $session->id,
            orderId: $session->order_id,
            documentTypes: $documentsToGenerate,
            ownerType: $session->owner_type,
            ownerId: $session->owner_id,
            ownerIsGlobal: $session->owner_type === null && $session->owner_id === null,
        )->onQueue($queue)->afterCommit();

        $event = new DocumentsDispatched(
            session: $session,
            orderId: $session->order_id,
            documents: $documentsToGenerate,
            queue: $queue,
        );
        $session->getConnection()->afterCommit(
            static fn () => OwnerContext::withOwner($owner, static fn () => event($event)),
        );

        return $this->success('Document generation dispatched', [
            'documents' => $documentsToGenerate,
            'order_id' => $session->order_id,
            'queue' => $queue,
        ]);
    }
}
