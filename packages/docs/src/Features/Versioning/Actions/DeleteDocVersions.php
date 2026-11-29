<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Versioning\Actions;

use AIArmada\Docs\Features\Versioning\Models\DocVersion;

final readonly class DeleteDocVersions
{
    public function execute(string $docId): void
    {
        DocVersion::query()
            ->withoutOwnerScope()
            ->where('doc_id', $docId)
            ->delete();
    }
}
