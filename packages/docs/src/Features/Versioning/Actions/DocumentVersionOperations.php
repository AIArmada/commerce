<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Versioning\Actions;

use AIArmada\Docs\Contracts\DocumentVersions;

final readonly class DocumentVersionOperations implements DocumentVersions
{
    public function __construct(
        private DeleteDocVersions $deleteDocVersions,
        private CreateDocVersion $createDocVersion,
    ) {}

    public function capture(string $docId, ?string $summary = null): string
    {
        return $this->createDocVersion->execute($docId, $summary);
    }

    public function restore(string $versionId, ?string $summary = null): void
    {
        app(RestoreDocVersion::class)->execute($versionId, $summary);
    }

    public function deleteForDocument(string $docId): void
    {
        $this->deleteDocVersions->execute($docId);
    }
}
