<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Contracts;

use AIArmada\Referrals\Data\ReferralAffiliateAwardResult;

interface ReferralAffiliateAwardPort
{
    public function available(): bool;

    public function postingAvailable(): bool;

    /** @param array<string, mixed> $attributes */
    public function post(string $affiliateId, string $awardKey, int $amountMinor, string $currency, array $attributes = []): ReferralAffiliateAwardResult;

    public function reverse(string $conversionId, string $awardKey, string $reason): void;

    public function conversionConnectionName(): ?string;
}
