<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Data;

final readonly class ReferralVoucherCreation
{
    public function __construct(
        public ?string $code,
        public bool $handleMissing,
    ) {}
}
