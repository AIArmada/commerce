<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\Referrals\Actions\Results\ReferralQualificationResult;
use AIArmada\Referrals\Enums\ReferralRewardStatus;
use AIArmada\Referrals\Support\ReferralDatabase;
use LogicException;

final class VerifiedServiceIncentives
{
    public function grant(string $inviteId, string $scopeReference, string $externalReference, string $eventType): ReferralQualificationResult
    {
        return ReferralDatabase::connection()->transaction(function () use ($inviteId, $scopeReference, $externalReference, $eventType): ReferralQualificationResult {
            $qualified = app(QualifyReferral::class)->verifiedService($inviteId, $scopeReference, $externalReference, $eventType);

            foreach ($qualified->rewards as $reward) {
                if ($reward->status === ReferralRewardStatus::Reversed) {
                    return $qualified;
                }
            }

            $rewards = [];
            foreach ($qualified->rewards as $reward) {
                $fulfilled = app(FulfillReferralReward::class)->handle($reward);

                if ($fulfilled->status !== ReferralRewardStatus::Fulfilled) {
                    throw new LogicException('Verified service incentive fulfillment did not complete.');
                }

                $rewards[] = $fulfilled;
            }

            return new ReferralQualificationResult($qualified->invite->fresh() ?? throw new LogicException('Qualified invite disappeared.'), $rewards);
        });
    }

    public function reverse(string $inviteId, string $scopeReference, string $externalReference, string $eventType, string $correctionReference, string $operation): ReferralQualificationResult
    {
        return app(ReverseReferralReward::class)->verifiedService($inviteId, $scopeReference, $externalReference, $eventType, $correctionReference, $operation);
    }
}
