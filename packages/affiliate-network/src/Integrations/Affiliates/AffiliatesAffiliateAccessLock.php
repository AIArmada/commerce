<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Integrations\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\AffiliateAccessLock;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;

final class AffiliatesAffiliateAccessLock implements AffiliateAccessLock
{
    public function __construct(private readonly AffiliateAccessGuard $guard) {}

    public function lockForWrite(string $affiliateId, int $connectionIdentity): void
    {
        $this->guard->lockForWrite($affiliateId, $connectionIdentity);
    }
}
