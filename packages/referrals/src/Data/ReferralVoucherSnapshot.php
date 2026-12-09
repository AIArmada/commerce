<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Data;

final readonly class ReferralVoucherSnapshot
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public ?array $metadata,
        public mixed $usageLimit,
        public mixed $usageLimitPerUser,
        public mixed $value,
        public mixed $currency,
        public mixed $type,
        public bool $redeemable,
        public bool $expired,
    ) {}
}
