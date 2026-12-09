<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Data;

final readonly class ReferralVoucherExpiry
{
    public function __construct(
        public bool $handleMissing,
        public bool $expired,
    ) {}
}
