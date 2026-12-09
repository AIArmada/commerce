<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Drivers;

use AIArmada\Referrals\Contracts\ReferralAffiliateAwardPort;
use AIArmada\Referrals\Contracts\ReferralAffiliateResolver;
use AIArmada\Referrals\Contracts\ReferralRewardFulfillment;
use AIArmada\Referrals\Data\ReferralFulfillmentResult;
use AIArmada\Referrals\Data\ReferralRewardContext;
use Throwable;

final class AffiliatesCashFulfillment implements ReferralRewardFulfillment
{
    public function __construct(
        private readonly ReferralAffiliateResolver $affiliateResolver,
        private readonly ReferralAffiliateAwardPort $awards,
    ) {}

    public function fulfill(ReferralRewardContext $reward): ReferralFulfillmentResult
    {
        if (! $this->awards->available()) {
            return ReferralFulfillmentResult::failed('The affiliates award API is unavailable.');
        }

        if ($reward->amountMinor === null || $reward->amountMinor < 1 || $reward->currency === null) {
            return ReferralFulfillmentResult::failed('Affiliate cash rewards require a positive amount and explicit currency.');
        }

        $affiliate = $this->affiliateResolver->resolve($reward);

        if ($affiliate === null || $affiliate->id === '') {
            return ReferralFulfillmentResult::failed('No affiliate recipient is configured for this referral beneficiary.');
        }

        if ($reward->connectionName === '' || $affiliate->connectionName !== $reward->connectionName) {
            return ReferralFulfillmentResult::failed('Affiliate cash referral fulfilment requires a shared database connection.');
        }

        $inviteId = (string) $reward->inviteId;
        $side = $reward->side;
        $awardKey = 'referrals:award:' . $inviteId . ':' . $side;

        try {
            $result = $this->awards->post(
                $affiliate->id,
                $awardKey,
                $reward->amountMinor,
                $reward->currency,
                [
                    'origin' => 'referrals',
                    'source_ref' => $inviteId,
                    'external_reference' => (string) $reward->qualificationBusinessKey,
                ],
            );
        } catch (Throwable $exception) {
            report($exception);

            return ReferralFulfillmentResult::failed('Affiliate award failed.');
        }

        if (! $result->accepted) {
            return ReferralFulfillmentResult::failed('Affiliate award was refused with disposition [' . $result->disposition . '].');
        }

        $conversionId = $result->conversionId;

        if ($conversionId === null || $conversionId === '') {
            return ReferralFulfillmentResult::failed('The affiliates award result did not include a conversion id.');
        }

        return ReferralFulfillmentResult::fulfilled($conversionId);
    }

    public function reverse(ReferralRewardContext $reward, string $reason): ReferralFulfillmentResult
    {
        $conversionId = $reward->externalReference;

        if (! is_string($conversionId) || $conversionId === '' || ! $this->awards->postingAvailable()) {
            return ReferralFulfillmentResult::failed('Affiliate reversal requires the stored conversion id and affiliates package.');
        }

        $connectionName = $this->awards->conversionConnectionName();

        if ($connectionName === null) {
            return ReferralFulfillmentResult::failed('The affiliates conversion model is unavailable.');
        }

        if ($reward->connectionName === '' || $connectionName !== $reward->connectionName) {
            return ReferralFulfillmentResult::failed('Affiliate cash referral reversal requires a shared database connection.');
        }

        $inviteId = (string) $reward->inviteId;
        $side = $reward->side;
        $awardKey = 'referrals:award:' . $inviteId . ':' . $side;

        try {
            $this->awards->reverse($conversionId, $awardKey, $reason);
        } catch (Throwable $exception) {
            report($exception);

            return ReferralFulfillmentResult::failed('Affiliate reversal failed.');
        }

        return ReferralFulfillmentResult::fulfilled($conversionId);
    }
}
