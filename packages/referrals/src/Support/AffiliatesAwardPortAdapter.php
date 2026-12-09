<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Support;

use AIArmada\Affiliates\Data\AwardRecipient;
use AIArmada\Affiliates\Features\Conversions\Api\AwardPosting;
use AIArmada\Referrals\Contracts\ReferralAffiliateAwardPort;
use AIArmada\Referrals\Data\ReferralAffiliateAwardResult;

final class AffiliatesAwardPortAdapter implements ReferralAffiliateAwardPort
{
    public function available(): bool
    {
        return class_exists(AwardRecipient::class) && interface_exists(AwardPosting::class);
    }

    public function postingAvailable(): bool
    {
        return interface_exists(AwardPosting::class);
    }

    public function post(string $affiliateId, string $awardKey, int $amountMinor, string $currency, array $attributes = []): ReferralAffiliateAwardResult
    {
        $result = app(AwardPosting::class)->post($affiliateId, $awardKey, $amountMinor, $currency, $attributes);
        $conversionId = $result->conversion?->id;

        return new ReferralAffiliateAwardResult(
            accepted: $result->isCreated() || $result->isReplayed(),
            disposition: $result->disposition->value,
            conversionId: $conversionId === null || $conversionId === '' ? null : (string) $conversionId,
        );
    }

    public function reverse(string $conversionId, string $awardKey, string $reason): void
    {
        app(AwardPosting::class)->reverse($conversionId, $awardKey, $reason);
    }

    public function conversionConnectionName(): ?string
    {
        if (! $this->postingAvailable()) {
            return null;
        }

        return (string) config('database.default', '');
    }
}
