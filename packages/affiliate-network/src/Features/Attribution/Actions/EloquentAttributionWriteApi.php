<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Actions;

use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionWriteApi;

final readonly class EloquentAttributionWriteApi implements AttributionWriteApi
{
    public function __construct(
        private readonly DeleteOfferLinks $deleteOfferLinks,
        private readonly RecordLinkCounters $recordLinkCounters,
        private readonly RecountLinkCounters $recountLinkCounters,
    ) {}

    public function recordLinkCounters(string $linkId, int $revenueDeltaMinor, int $conversionDelta = 1): void
    {
        $this->recordLinkCounters->execute($linkId, $revenueDeltaMinor, $conversionDelta);
    }

    public function setLinkCounters(string $linkId, int $conversions, int $revenueMinor): void
    {
        $this->recountLinkCounters->execute($linkId, $conversions, $revenueMinor);
    }

    public function deleteForOffer(string $offerId): void
    {
        $this->deleteOfferLinks->execute($offerId);
    }
}
