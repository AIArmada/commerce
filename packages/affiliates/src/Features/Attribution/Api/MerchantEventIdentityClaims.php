<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface MerchantEventIdentityClaims
{
    public function assertSharedTransaction(int $connectionIdentity): void;

    public function assertOrClaim(VerifiedMerchantEvent $event): void;

    public function assertClaimed(VerifiedMerchantEvent $event): void;

    public function bindPosting(VerifiedMerchantEvent $event, string $route, int $connectionIdentity): void;

    public function assertPostingRoute(VerifiedMerchantEvent $event, string $route, int $connectionIdentity): void;
}
