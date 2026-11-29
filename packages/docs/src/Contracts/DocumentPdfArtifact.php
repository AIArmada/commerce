<?php

declare(strict_types=1);

namespace AIArmada\Docs\Contracts;

interface DocumentPdfArtifact
{
    public function resolve(string $docId): string;
}
