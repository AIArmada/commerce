<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Lifecycle\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentDeletion;
use Closure;

final readonly class DeleteDocument implements DocumentDeletion
{
    public function execute(Doc $document, Closure $delete): ?bool
    {
        if (! $document->exists) {
            return null;
        }

        return $document->getConnection()->transaction(function () use ($document, $delete): ?bool {
            if (config('docs.owner.enabled', false)) {
                OwnerWriteGuard::findOrFailForOwner(Doc::class, (string) $document->getKey());
            }

            $document->newQuery()->forOwner()->lockForUpdate()->findOrFail($document->getKey());
            $document->refresh();

            return $delete();
        });
    }
}
