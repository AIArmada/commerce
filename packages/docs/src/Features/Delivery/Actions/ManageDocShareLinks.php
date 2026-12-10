<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Delivery\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Contracts\DocumentSharing;
use AIArmada\Docs\Data\IssuedShareLink;
use AIArmada\Docs\Data\ShareLinkAction;
use AIArmada\Docs\Data\ShareLinkData;
use AIArmada\Docs\Features\Delivery\Models\DocShareLink;
use AIArmada\Docs\Models\Doc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

final readonly class ManageDocShareLinks implements DocumentSharing
{
    public function __construct(
        private DocumentPdfPublisher $pdfPublisher,
    ) {}

    public function issue(string $docId, ShareLinkData $data): IssuedShareLink
    {
        $actions = array_values($data->allowedActionValues());
        $plainToken = Str::random(48);

        $issued = (new Doc)->getConnection()->transaction(function () use ($docId, $data, $actions, $plainToken): array {
            $doc = $this->lockDocument($docId);
            $owner = OwnerContext::fromTypeAndIdOrFail($doc->owner_type, $doc->owner_id);

            return OwnerContext::withOwner($owner, function () use ($doc, $data, $actions, $plainToken, $owner): array {
                $link = new DocShareLink([
                    'doc_id' => $doc->getKey(),
                    'token_hash' => hash('sha256', $plainToken),
                    'allowed_actions' => $actions,
                    'expires_at' => $data->expiresAt ?? CarbonImmutable::now()->addDays((int) config('docs.sharing.default_expiry_days', 30)),
                ]);

                if (! $link->save()) {
                    throw new RuntimeException('Document share link creation was cancelled.');
                }

                return [
                    'link' => new IssuedShareLink((string) $link->getKey(), $plainToken, $actions),
                    'owner' => $owner,
                ];
            });
        });

        if (in_array(ShareLinkAction::Pdf->value, $actions, true)) {
            try {
                OwnerContext::withOwner(
                    $issued['owner'],
                    fn (): string => $this->pdfPublisher->execute($docId),
                );
            } catch (Throwable $exception) {
                $this->deleteFailedLink((string) $issued['link']->id, $issued['owner']);

                throw $exception;
            }
        }

        return $issued['link'];
    }

    private function deleteFailedLink(string $linkId, ?Model $owner): void
    {
        try {
            OwnerContext::withOwner(
                $owner,
                static fn (): mixed => DocShareLink::query()->whereKey($linkId)->delete(),
            );
        } catch (Throwable $exception) {
            Log::warning('docs.share_link_cleanup_failed', [
                'share_link_id' => $linkId,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    public function revokeAll(string $docId): void
    {
        (new Doc)->getConnection()->transaction(function () use ($docId): void {
            $doc = $this->lockDocument($docId);
            OwnerContext::withOwner(OwnerContext::fromTypeAndIdOrFail($doc->owner_type, $doc->owner_id), function () use ($doc): void {
                DocShareLink::query()
                    ->forOwner(includeGlobal: false)
                    ->where('doc_id', $doc->getKey())
                    ->where('owner_type', $doc->owner_type)
                    ->where('owner_id', $doc->owner_id)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => CarbonImmutable::now()]);
            });
        });
    }

    public function resolve(string $plainToken, ShareLinkAction $action): DocShareLink
    {
        return (new DocShareLink)->getConnection()->transaction(function () use ($plainToken, $action): DocShareLink {
            $link = DocShareLink::query()
                ->withoutOwnerScope()
                ->where('token_hash', hash('sha256', $plainToken))
                ->lockForUpdate()
                ->first();

            if (! $link instanceof DocShareLink || $link->isRevoked() || $link->isExpired() || ! $link->allows($action)) {
                throw new NotFoundHttpException('Document link not found.');
            }

            try {
                $owner = OwnerContext::fromTypeAndIdOrFail($link->owner_type, $link->owner_id);
            } catch (Throwable) {
                throw new NotFoundHttpException('Document link not found.');
            }

            return OwnerContext::withOwner($owner, function () use ($link): DocShareLink {
                $doc = Doc::query()->forOwner()->find($link->doc_id);

                if (! $doc instanceof Doc || $doc->owner_type !== $link->owner_type || (string) $doc->owner_id !== (string) $link->owner_id) {
                    throw new NotFoundHttpException('Document link not found.');
                }

                $link->setRelation('doc', $doc);
                if (! $link->forceFill([
                    'access_count' => (int) $link->access_count + 1,
                    'last_accessed_at' => CarbonImmutable::now(),
                ])->save()) {
                    throw new RuntimeException('Document share link access recording was cancelled.');
                }

                return $link;
            });
        });
    }

    private function lockDocument(string $docId): Doc
    {
        if (OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            OwnerWriteGuard::findOrFailForOwner(Doc::class, $docId);
        }

        return Doc::query()->forOwner(includeGlobal: false)->lockForUpdate()->findOrFail($docId);
    }
}
