<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Lifecycle\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Contracts\PdfRenderer;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRendering;
use AIArmada\Docs\Support\DocPdfPath;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;

final readonly class StoreDocumentPdf implements DocumentPdfPublisher
{
    public function __construct(
        private DocumentRendering $renderer,
        private PdfRenderer $pdfRenderer,
    ) {}

    public function execute(string $id): string
    {
        $connection = (new Doc)->getConnection();

        if ($connection->transactionLevel() > 0) {
            throw new LogicException('Document PDFs must be published after the surrounding database transaction commits.');
        }

        if (OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            OwnerWriteGuard::findOrFailForOwner(Doc::class, $id);
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $snapshot = Doc::query()->forOwner(includeGlobal: false)->findOrFail($id);
            [$html, $options, $fingerprint] = $this->renderer->pdfInput($snapshot);
            $path = DocPdfPath::forDocument($snapshot->doc_type, $id, $fingerprint);
            $disk = DocPdfPath::diskForType($snapshot->doc_type);
            $storage = Storage::disk($disk);

            if ($snapshot->pdf_path === $path && $snapshot->pdf_fingerprint === $fingerprint && $storage->exists($path)) {
                return $path;
            }

            $bytes = $this->pdfRenderer->render($html, $options);

            if (! $storage->exists($path) && ! $storage->put($path, $bytes)) {
                throw new RuntimeException('Document PDF could not be stored.');
            }

            $published = $connection->transaction(function () use ($id, $fingerprint, $path, $disk): bool {
                $locked = Doc::query()->forOwner(includeGlobal: false)->lockForUpdate()->findOrFail($id);
                [, , $currentFingerprint] = $this->renderer->pdfInput($locked);

                if ($currentFingerprint !== $fingerprint
                    || DocPdfPath::forDocument($locked->doc_type, $id, $fingerprint) !== $path
                    || DocPdfPath::diskForType($locked->doc_type) !== $disk) {
                    return false;
                }

                $locked->forceFill(['pdf_path' => $path, 'pdf_fingerprint' => $fingerprint])->save();

                return true;
            });

            if ($published) {
                return $path;
            }
        }

        throw new RuntimeException('Document changed during PDF generation. Retry the request.');
    }
}
