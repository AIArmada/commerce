<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface MerchantEventIdentityClaims
{
    public function assertOrClaim(VerifiedMerchantEvent $event): void;

    public function assertClaimed(VerifiedMerchantEvent $event): void;
}
