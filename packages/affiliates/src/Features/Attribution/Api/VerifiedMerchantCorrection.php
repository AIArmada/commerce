<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

final readonly class VerifiedMerchantCorrection
{
    public function __construct(
        public string $provider,
        public string $providerCorrectionId,
        public string $originalProvider,
        public string $originalProviderEventId,
        public string $scopeReference,
        public string $externalReference,
        public string $eventType,
        public string $correctionReference,
        public string $operation,
        public int $previousRevenueMinor,
        public int $newRevenueMinor,
        public string $currency,
        public CarbonImmutable $occurredAt,
    ) {}
}
