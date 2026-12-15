<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface PromotionRedemptionVerifier
{
    public function verify(string $scopeReference, string $evidenceReference): ?VerifiedPromotionRedemption;
}
