<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Lifecycle\Actions;

use AIArmada\Docs\Contracts\DocumentPdfArtifact;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRendering;
use AIArmada\Docs\Support\DocPdfPath;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final readonly class ResolveStoredDocumentPdf implements DocumentPdfArtifact
{
    public function __construct(
        private DocumentRendering $renderer,
    ) {}

    public function resolve(string $docId): string
    {
        $doc = Doc::query()->forOwner()->find($docId);

        if (! $doc instanceof Doc || $doc->pdf_path === null || $doc->pdf_fingerprint === null) {
            throw (new ModelNotFoundException)->setModel(Doc::class, [$docId]);
        }

        try {
            [, , $fingerprint] = $this->renderer->pdfInput($doc);
        } catch (Throwable $exception) {
            throw new RuntimeException('The stored document PDF cannot be verified.', previous: $exception);
        }

        $path = DocPdfPath::forDocument($doc->doc_type, $docId, $fingerprint);

        if ($doc->pdf_fingerprint !== $fingerprint || $doc->pdf_path !== $path) {
            throw new RuntimeException('The stored document PDF is stale.');
        }

        if (! Storage::disk(DocPdfPath::diskForType($doc->doc_type))->exists($path)) {
            throw new RuntimeException('The stored document PDF is missing.');
        }

        return $path;
    }
}
