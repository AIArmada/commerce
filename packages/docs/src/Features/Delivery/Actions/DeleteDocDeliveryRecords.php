<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Delivery\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Contracts\DocumentDeliveryRecords;
use AIArmada\Docs\Models\Doc;
use LogicException;

final readonly class DeleteDocDeliveryRecords implements DocumentDeliveryRecords
{
    public function deleteForDocument(string $docId): void
    {
        $connection = (new Doc)->getConnection();

        $connection->transaction(function () use ($docId, $connection): void {
            $doc = OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled
                ? OwnerWriteGuard::findOrFailForOwner(Doc::class, $docId, lockForUpdate: true)
                : Doc::query()->forOwner()->lockForUpdate()->findOrFail($docId);

            $emails = $doc->emails();
            $links = $doc->shareLinks();

            if ($emails->getRelated()->getConnection() !== $connection || $links->getRelated()->getConnection() !== $connection) {
                throw new LogicException('Document delivery record deletion requires a shared database connection.');
            }

            OwnerContext::withOwner(OwnerContext::fromTypeAndIdOrFail($doc->owner_type, $doc->owner_id), function () use ($emails, $links): void {
                $emails->withoutOwnerScope()->delete();
                $links->withoutOwnerScope()->delete();
            });
        });
    }
}
