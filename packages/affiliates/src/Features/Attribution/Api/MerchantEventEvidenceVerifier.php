<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface MerchantEventEvidenceVerifier
{
    public function verify(string $scopeReference, string $externalReference, string $eventType): ?VerifiedMerchantEvent;
}
