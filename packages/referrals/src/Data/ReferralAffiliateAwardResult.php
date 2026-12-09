<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Data;

final readonly class ReferralAffiliateAwardResult
{
    public function __construct(
        public bool $accepted,
        public string $disposition,
        public ?string $conversionId,
    ) {}
}
