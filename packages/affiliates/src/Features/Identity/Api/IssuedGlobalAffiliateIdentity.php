<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

final readonly class IssuedGlobalAffiliateIdentity
{
    public function __construct(
        public string $affiliateId,
        public IssuedIdentityProof $activityCredential,
        public IssuedIdentityProof $ownershipCapability,
    ) {}
}
