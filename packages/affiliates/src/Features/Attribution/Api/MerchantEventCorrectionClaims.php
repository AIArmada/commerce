<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface MerchantEventCorrectionClaims
{
    public function assertOrClaim(VerifiedMerchantCorrection $correction, string $route): void;

    public function assertClaimed(VerifiedMerchantCorrection $correction, string $route, int $connectionIdentity): void;
}
