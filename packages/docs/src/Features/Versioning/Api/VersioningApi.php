<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Versioning\Api;

interface VersioningApi
{
    /** @return class-string */
    public function versionModelClass(): string;

    public function restoreVersion(string $versionId, ?string $summary = null): void;

    /** @return array<string, mixed> */
    public function versionSnapshot(string $versionId): array;
}
