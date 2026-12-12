<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Versioning\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Models\Doc;

final readonly class DeleteDocVersions
{
    public function execute(string $docId): void
    {
        (new Doc)->getConnection()->transaction(function () use ($docId): void {
            $doc = $this->lockDocument($docId);

            OwnerContext::withOwner(OwnerContext::fromTypeAndIdOrFail($doc->owner_type, $doc->owner_id), function () use ($doc): void {
                $doc->versions()->withoutOwnerScope()->delete();
            });
        });
    }

    private function lockDocument(string $docId): Doc
    {
        if (OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            return OwnerWriteGuard::findOrFailForOwner(Doc::class, $docId, lockForUpdate: true);
        }

        return Doc::query()->forOwner()->lockForUpdate()->findOrFail($docId);
    }
}
