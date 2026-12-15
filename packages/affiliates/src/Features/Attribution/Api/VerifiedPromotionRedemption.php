<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

final readonly class VerifiedPromotionRedemption
{
    public function __construct(
        public string $provider,
        public string $providerRedemptionId,
        public string $evidenceReference,
        public string $promotionCodeId,
        public string $scopeReference,
        public string $programId,
        public string $affiliateId,
        public string $externalReference,
        public string $eventType,
        public int $revenueMinor,
        public string $currency,
        public CarbonImmutable $occurredAt,
        public CarbonImmutable $redeemedAt,
    ) {}
}
