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

    public function identityKey(): string
    {
        return hash('sha256', json_encode([$this->provider, $this->providerCorrectionId], JSON_THROW_ON_ERROR));
    }

    public function originalIdentityKey(): string
    {
        return hash('sha256', json_encode([$this->originalProvider, $this->originalProviderEventId], JSON_THROW_ON_ERROR));
    }

    public function commercialKey(): string
    {
        return hash('sha256', json_encode([$this->scopeReference, $this->externalReference, $this->eventType], JSON_THROW_ON_ERROR));
    }

    public function referenceKey(): string
    {
        return hash('sha256', json_encode([$this->commercialKey(), $this->correctionReference], JSON_THROW_ON_ERROR));
    }

    public function termsHash(): string
    {
        return hash('sha256', json_encode([
            $this->originalIdentityKey(),
            $this->referenceKey(),
            $this->operation,
            $this->previousRevenueMinor,
            $this->newRevenueMinor,
            mb_strtoupper($this->currency),
            $this->occurredAt->utc()->startOfSecond()->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
    }
}
