<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

interface AffiliateAccessLock
{
    public function lockForWrite(string $affiliateId, int $connectionIdentity): void;
}
