<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Versioning\Api;

interface VersioningApi
{
    public function versionModelClass(): string;

    public function restoreVersion(string $versionId, ?string $summary = null): void;

    public function versionDocumentId(string $versionId): string;

    /** @return array<string, mixed> */
    public function versionSnapshot(string $versionId): array;
}
