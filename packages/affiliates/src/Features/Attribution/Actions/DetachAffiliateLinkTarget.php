<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Links\Actions\DetachLinkSubject;
use AIArmada\Links\Models\Link;
use Illuminate\Support\Str;
use LogicException;

final readonly class DetachAffiliateLinkTarget
{
    public function __construct(
        private AffiliateAccessGuard $accessGuard,
        private ?DetachLinkSubject $detachLinkSubject = null,
    ) {}

    public function handle(string $linkId): void
    {
        $detachLinkSubject = $this->detachLinkSubject;

        if (! Str::isUuid($linkId) || $detachLinkSubject === null) {
            return;
        }

        $link = AffiliateLink::query()->whereKey($linkId)->first();
        if ($link === null) {
            return;
        }

        $connection = $link->getConnection();
        if ($connection !== (new Link)->getConnection()) {
            throw new LogicException('Tracking link detachment requires a shared database connection.');
        }

        $connection->transaction(function () use ($link, $connection, $detachLinkSubject): void {
            $this->accessGuard->lockForWrite($link->affiliate_id, spl_object_id($connection));
            $locked = AffiliateLink::query()->whereKey($link->getKey())->where('affiliate_id', $link->affiliate_id)->lockForUpdate()->firstOrFail();
            $tracked = $locked->trackedLink()->first();
            if ($tracked instanceof Link) {
                $detachLinkSubject->handle($tracked, $locked->getMorphClass(), (string) $locked->getKey());
            }
        });
    }
}
