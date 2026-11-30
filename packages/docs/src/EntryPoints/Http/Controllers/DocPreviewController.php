<?php

declare(strict_types=1);

namespace AIArmada\Docs\EntryPoints\Http\Controllers;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Enums\RenderAudience;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRendering;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DocPreviewController
{
    public function __invoke(Doc | string $doc, DocumentRendering $renderer): Response
    {
        $ownerEnabled = OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled;

        if ($doc instanceof Doc) {
            if ($ownerEnabled) {
                try {
                    /** @var Doc $docModel */
                    $docModel = OwnerWriteGuard::findOrFailForOwner(
                        Doc::class,
                        (string) $doc->getKey(),
                        OwnerContext::CURRENT,
                        OwnerScopeConfigFactory::fromConfig('docs.owner')->includeGlobal,
                    );
                } catch (AuthorizationException) {
                    throw new NotFoundHttpException('Document not found.');
                }
            } else {
                $docModel = $doc;
            }
        } else {
            if ($ownerEnabled) {
                try {
                    /** @var Doc $docModel */
                    $docModel = OwnerWriteGuard::findOrFailForOwner(
                        Doc::class,
                        $doc,
                        OwnerContext::CURRENT,
                        OwnerScopeConfigFactory::fromConfig('docs.owner')->includeGlobal,
                    );
                } catch (AuthorizationException) {
                    throw new NotFoundHttpException('Document not found.');
                }
            } else {
                $docModel = Doc::query()->find($doc);

                if (! $docModel instanceof Doc) {
                    throw new NotFoundHttpException('Document not found.');
                }
            }
        }

        $render = fn (): string => $renderer->renderHtml($docModel, RenderAudience::AdminPreview)->toHtml();

        $html = $ownerEnabled && ! $docModel->hasOwner() && ! OwnerContext::isExplicitGlobal()
            ? OwnerContext::withOwner(null, $render)
            : $render();

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }
}
