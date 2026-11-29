<?php

declare(strict_types=1);

namespace AIArmada\Docs\EntryPoints\Http\Controllers;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Support\DocPdfPath;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DocDownloadController
{
    public function __invoke(Doc | string $doc, DocumentPdfPublisher $storePdf): BinaryFileResponse | StreamedResponse
    {
        $ownerEnabled = (bool) config('docs.owner.enabled', false);
        $includeGlobal = (bool) config('docs.owner.include_global', false);

        if ($doc instanceof Doc) {
            $docModel = $doc;
        } elseif ($ownerEnabled) {
            try {
                /** @var Doc $docModel */
                $docModel = OwnerWriteGuard::findOrFailForOwner(Doc::class, $doc, OwnerContext::CURRENT, $includeGlobal);
            } catch (AuthorizationException) {
                throw new NotFoundHttpException('Document not found.');
            }
        } else {
            $docModel = Doc::query()->find($doc);

            if (! $docModel instanceof Doc) {
                throw new NotFoundHttpException('Document not found.');
            }
        }

        $owner = $ownerEnabled && ! $docModel->hasOwner() && ! OwnerContext::isExplicitGlobal()
            ? null
            : OwnerContext::resolve();

        $path = $ownerEnabled
            ? OwnerContext::withOwner($owner, fn (): string => $storePdf->execute((string) $docModel->getKey()))
            : $storePdf->execute((string) $docModel->getKey());

        $disk = DocPdfPath::diskForType($docModel->doc_type);

        return Storage::disk($disk)->download($path, DocPdfPath::filename($docModel->doc_number, $docModel->doc_type), [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
