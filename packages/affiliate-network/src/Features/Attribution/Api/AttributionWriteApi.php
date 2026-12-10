<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Api;

interface AttributionWriteApi
{
    public function recordLinkCounters(string $linkId, int $revenueDeltaMinor, int $conversionDelta = 1): void;

    public function setLinkCounters(string $linkId, int $conversions, int $revenueMinor): void;

    public function deleteForOffer(string $offerId): void;
}
