<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Delivery\EntryPoints\Http\Controllers;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Data\ShareLinkAction;
use AIArmada\Docs\Enums\RenderAudience;
use AIArmada\Docs\Features\Delivery\Actions\ManageDocShareLinks;
use AIArmada\Docs\Runtime\DocumentRendering;
use AIArmada\Docs\Support\DocPdfPath;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

final class DocShareController
{
    public function show(string $token, DocumentRendering $renderer, ManageDocShareLinks $sharing): Response
    {
        $shareLink = $sharing->resolve($token, ShareLinkAction::View);

        return OwnerContext::withOwner(
            OwnerContext::fromTypeAndIdOrFail($shareLink->owner_type, $shareLink->owner_id),
            fn (): Response => response(
                $renderer->renderHtml($shareLink->doc, RenderAudience::CustomerView)->toHtml(),
                200,
                $this->shareResponseHeaders([
                    'Content-Type' => 'text/html; charset=UTF-8',
                ]),
            )
        );
    }

    public function pdf(string $token, DocumentPdfPublisher $publisher, ManageDocShareLinks $sharing): Response
    {
        $shareLink = $sharing->resolve($token, ShareLinkAction::Pdf);
        $doc = $shareLink->doc;

        return OwnerContext::withOwner(
            OwnerContext::fromTypeAndIdOrFail($shareLink->owner_type, $shareLink->owner_id),
            function () use ($doc, $publisher): Response {
                $path = $publisher->execute((string) $doc->getKey());

                return Storage::disk(DocPdfPath::diskForType($doc->doc_type))->download(
                    $path,
                    DocPdfPath::filename($doc->doc_number, $doc->doc_type),
                    [
                        ...$this->shareResponseHeaders(),
                        'Content-Type' => 'application/pdf',
                    ],
                );
            }
        );
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function shareResponseHeaders(array $headers = []): array
    {
        return array_merge([
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ], $headers);
    }
}
