<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface MerchantCorrectionEvidenceVerifier
{
    public function verify(string $scopeReference, string $externalReference, string $eventType, string $correctionReference, string $operation): ?VerifiedMerchantCorrection;
}
