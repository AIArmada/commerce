<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

final readonly class VerifiedMerchantEvent
{
    public function __construct(
        public string $provider,
        public string $providerEventId,
        public string $scopeReference,
        public string $externalReference,
        public string $eventType,
        public int $revenueMinor,
        public string $currency,
        public CarbonImmutable $occurredAt,
        public ?CarbonImmutable $engineTouchAt,
        public ?string $networkClickId = null,
        public ?string $redemptionReference = null,
        public ?string $localOrderId = null,
    ) {}
}
