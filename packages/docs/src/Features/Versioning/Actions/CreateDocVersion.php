<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Versioning\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Features\Versioning\Models\DocVersion;
use AIArmada\Docs\Models\Doc;
use Carbon\CarbonImmutable;
use RuntimeException;

final readonly class CreateDocVersion
{
    public function execute(string $docId, ?string $summary = null): string
    {
        if (OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            OwnerWriteGuard::findOrFailForOwner(
                Doc::class,
                $docId,
                message: 'Document is not available in the current owner scope.',
            );
        }

        return (new Doc)->getConnection()->transaction(function () use ($docId, $summary): string {
            $lockedDoc = Doc::query()
                ->forOwner()
                ->lockForUpdate()
                ->findOrFail($docId);

            return OwnerContext::withOwner(OwnerContext::fromTypeAndIdOrFail($lockedDoc->owner_type, $lockedDoc->owner_id), function () use ($lockedDoc, $summary): string {
                $latest = (int) $lockedDoc->versions()->max('version_number');

                if ($latest >= 2147483647) {
                    throw new RuntimeException('Document version number exhausted.');
                }

                $version = new DocVersion([
                    'doc_id' => $lockedDoc->getKey(),
                    'version_number' => $latest + 1,
                    'snapshot' => $lockedDoc->attributesToArray(),
                    'change_summary' => $summary,
                    'changed_by' => auth()->id(),
                    'created_at' => CarbonImmutable::now(),
                ]);

                $version->save();

                return (string) $version->getKey();
            });
        });
    }
}
