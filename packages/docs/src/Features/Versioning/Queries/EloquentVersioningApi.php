<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Versioning\Queries;

use AIArmada\Docs\Features\Versioning\Actions\DocumentVersionOperations;
use AIArmada\Docs\Features\Versioning\Api\VersioningApi;
use AIArmada\Docs\Features\Versioning\Models\DocVersion;

final readonly class EloquentVersioningApi implements VersioningApi
{
    public function __construct(
        private DocumentVersionOperations $versions,
    ) {}

    public function versionModelClass(): string
    {
        return DocVersion::class;
    }

    public function restoreVersion(string $versionId, ?string $summary = null): void
    {
        $this->versions->restore($versionId, $summary);
    }

    public function versionDocumentId(string $versionId): string
    {
        return (string) DocVersion::query()->findOrFail($versionId)->doc_id;
    }

    public function versionSnapshot(string $versionId): array
    {
        $snapshot = DocVersion::query()->findOrFail($versionId)->snapshot;

        return is_array($snapshot) ? $snapshot : [];
    }
}
