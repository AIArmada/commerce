<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Lifecycle\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Contracts\DocumentApprovalRequests;
use AIArmada\Docs\Contracts\DocumentDeliveryRecords;
use AIArmada\Docs\Contracts\DocumentVersions;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentDeletion;
use Closure;
use LogicException;
use Throwable;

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

        $connection = $document->getConnection();

        if ($connection !== (new Doc)->getConnection()) {
            throw new LogicException('Document deletion requires the canonical database connection.');
        }

        foreach ([$document->versions(), $document->emails(), $document->shareLinks(), $document->approvals(), $document->statusHistories()] as $relation) {
            if ($relation->getRelated()->getConnection() !== $connection) {
                throw new LogicException('Document deletion requires a shared database connection.');
            }
        }

        $connection->beginTransaction();

        try {
            if (OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
                OwnerWriteGuard::findOrFailForOwner(Doc::class, (string) $document->getKey(), lockForUpdate: true);
            } else {
                $document->newQuery()->forOwner()->lockForUpdate()->findOrFail($document->getKey());
            }
            $document->refresh();

            $id = (string) $document->getKey();

            $this->versions->deleteForDocument($id);
            $this->deliveryRecords->deleteForDocument($id);
            $this->approvals->deleteForDocument($id);

            $document->statusHistories()->withoutOwnerScope()->delete();

            $deleted = $delete();

            if ($deleted === false) {
                $connection->rollBack();

                return false;
            }

            $connection->commit();

            return $deleted;
        } catch (Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }
}
