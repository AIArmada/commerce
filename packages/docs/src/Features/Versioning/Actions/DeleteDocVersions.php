<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Versioning\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Models\Doc;
use LogicException;

final readonly class DeleteDocVersions
{
    public function execute(string $docId): void
    {
        $connection = (new Doc)->getConnection();

        $connection->transaction(function () use ($docId, $connection): void {
            $doc = $this->lockDocument($docId);
            $versions = $doc->versions();

            if ($versions->getRelated()->getConnection() !== $connection) {
                throw new LogicException('Document version deletion requires a shared database connection.');
            }

            OwnerContext::withOwner(OwnerContext::fromTypeAndIdOrFail($doc->owner_type, $doc->owner_id), function () use ($versions): void {
                $versions->withoutOwnerScope()->delete();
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
