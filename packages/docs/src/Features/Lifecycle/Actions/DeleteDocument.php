<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Lifecycle\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Contracts\DocumentApprovalRequests;
use AIArmada\Docs\Contracts\DocumentDeliveryRecords;
use AIArmada\Docs\Contracts\DocumentVersions;
use AIArmada\Docs\Features\Lifecycle\Models\DocStatusHistory;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentDeletion;
use Closure;

final readonly class DeleteDocument implements DocumentDeletion
{
    public function __construct(
        private DocumentVersions $versions,
        private DocumentDeliveryRecords $deliveryRecords,
        private DocumentApprovalRequests $approvals,
    ) {}

    public function execute(Doc $document, Closure $delete): ?bool
    {
        if (! $document->exists) {
            return null;
        }

        return $document->getConnection()->transaction(function () use ($document, $delete): ?bool {
            if (OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
                OwnerWriteGuard::findOrFailForOwner(Doc::class, (string) $document->getKey());
            }

            $document->newQuery()->forOwner()->lockForUpdate()->findOrFail($document->getKey());
            $document->refresh();

            $id = (string) $document->getKey();

            $this->versions->deleteForDocument($id);
            $this->deliveryRecords->deleteForDocument($id);
            $this->approvals->deleteForDocument($id);

            DocStatusHistory::query()->withoutOwnerScope()->where('doc_id', $document->getKey())->delete();

            return $delete();
        });
    }
}
