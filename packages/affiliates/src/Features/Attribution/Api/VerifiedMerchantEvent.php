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

    public function identityKey(): string
    {
        return hash('sha256', json_encode([$this->provider, $this->providerEventId], JSON_THROW_ON_ERROR));
    }

    public function identityTermsHash(): string
    {
        return hash('sha256', json_encode([
            $this->scopeReference,
            $this->localOrderId,
            $this->localOrderId === null ? $this->externalReference : null,
            $this->eventType,
            $this->revenueMinor,
            mb_strtoupper($this->currency),
            $this->occurredAt->utc()->startOfSecond()->toIso8601String(),
            $this->engineTouchAt?->utc()->toISOString(),
            $this->networkClickId,
            $this->redemptionReference,
        ], JSON_THROW_ON_ERROR));
    }
}
