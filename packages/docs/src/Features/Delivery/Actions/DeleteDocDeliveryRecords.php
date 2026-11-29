<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Delivery\Actions;

use AIArmada\Docs\Contracts\DocumentDeliveryRecords;
use AIArmada\Docs\Features\Delivery\Models\DocEmail;
use AIArmada\Docs\Features\Delivery\Models\DocShareLink;

final readonly class DeleteDocDeliveryRecords implements DocumentDeliveryRecords
{
    public function deleteForDocument(string $docId): void
    {
        DocEmail::query()
            ->withoutOwnerScope()
            ->where('doc_id', $docId)
            ->delete();

        DocShareLink::query()
            ->withoutOwnerScope()
            ->where('doc_id', $docId)
            ->delete();
    }
}
