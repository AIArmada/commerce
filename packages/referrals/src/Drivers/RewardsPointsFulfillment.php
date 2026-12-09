<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Drivers;

use AIArmada\Referrals\Contracts\ReferralRewardFulfillment;
use AIArmada\Referrals\Contracts\ReferralRewardsPointsPort;
use AIArmada\Referrals\Data\ReferralFulfillmentResult;
use AIArmada\Referrals\Data\ReferralRewardContext;
use Throwable;

final class RewardsPointsFulfillment implements ReferralRewardFulfillment
{
    public function __construct(private readonly ReferralRewardsPointsPort $points) {}

    public function fulfill(ReferralRewardContext $reward): ReferralFulfillmentResult
    {
        if (! $this->points->sourceReaderAvailable() || ! $this->points->entitlementsAvailable()) {
            return ReferralFulfillmentResult::failed('The rewards entitlement API is unavailable.');
        }

        if ($reward->connectionName === '' || $this->points->connectionName() !== $reward->connectionName) {
            return ReferralFulfillmentResult::failed('Rewards points referral fulfilment requires a shared database connection.');
        }

        $businessKey = 'referrals:qualified:' . $reward->inviteId . ':' . $reward->side;

        try {
            $fact = $this->points->readSourceFact($businessKey);
        } catch (Throwable $exception) {
            report($exception);

            return ReferralFulfillmentResult::failed('The rewards source fact could not be read.');
        }

        if ($fact === null) {
            return ReferralFulfillmentResult::failed('The host RewardSourceFactReader does not recognize this referral business key.');
        }

        $recipientTypes = config('rewards.recipient_types', []);
        $expectedRecipientId = (string) $reward->beneficiaryId;
        $sourceRecipientId = $reward->side === 'referrer'
            ? $fact->sharerId
            : $fact->actorId;

        if ($fact->sourceBusinessKey !== $businessKey
            || $fact->outcome !== 'referral_qualified'
            || ! $fact->isAttributed
            || ! $fact->isClaimedIdentity
            || ! $fact->isValid
            || $fact->isCancelled
            || ! is_array($recipientTypes)
            || ! is_string($reward->beneficiaryType)
            || ! in_array($reward->beneficiaryType, $recipientTypes, true)
            || (string) $sourceRecipientId !== $expectedRecipientId) {
            return ReferralFulfillmentResult::failed('The host rewards source fact does not match the frozen referral beneficiary and outcome.');
        }

        $roleValue = $reward->side === 'referrer' ? 'sharer' : 'participant';
        $spec = $reward->spec;
        $familyKey = $spec['family_key'] ?? null;

        if ($familyKey !== null && ! is_string($familyKey)) {
            return ReferralFulfillmentResult::failed('The frozen referral family_key must be a string.');
        }

        try {
            $this->points->evaluatePoints(
                $businessKey,
                (string) $reward->beneficiaryType,
                $expectedRecipientId,
                $roleValue,
                $familyKey,
                $reward->points,
            );
        } catch (Throwable $exception) {
            report($exception);

            return ReferralFulfillmentResult::failed('The rewards points rail could not settle this side.');
        }

        return ReferralFulfillmentResult::fulfilled($businessKey);
    }

    public function reverse(ReferralRewardContext $reward, string $reason): ReferralFulfillmentResult
    {
        $businessKey = 'referrals:qualified:' . $reward->inviteId . ':' . $reward->side;

        if (! $this->points->entitlementsAvailable()) {
            return ReferralFulfillmentResult::failed('The rewards corrections API is unavailable.');
        }

        if ($reward->connectionName === '' || $this->points->connectionName() !== $reward->connectionName) {
            return ReferralFulfillmentResult::failed('Rewards points referral reversal requires a shared database connection.');
        }

        $roleValue = $reward->side === 'referrer' ? 'sharer' : 'participant';

        try {
            $this->points->reversePoints(
                $businessKey,
                (string) $reward->beneficiaryType,
                (string) $reward->beneficiaryId,
                $roleValue,
                'referral-reversal',
                [
                    'referral_reward_id' => $reward->id,
                    'invite_id' => $reward->inviteId,
                    'side' => $reward->side,
                    'reason' => $reason,
                ],
            );
        } catch (Throwable $exception) {
            report($exception);

            return ReferralFulfillmentResult::failed('The rewards corrections sweep could not be driven.');
        }

        return $this->stampVerifiedReversal($reward, $businessKey);
    }

    private function stampVerifiedReversal(ReferralRewardContext $reward, string $businessKey): ReferralFulfillmentResult
    {
        return ReferralFulfillmentResult::fulfilled($reward->externalReference ?? $businessKey, [
            'rewards_reversal' => 'verified_corrections_sweep',
            'rewards_reversal_business_key' => $businessKey,
        ]);
    }
}
