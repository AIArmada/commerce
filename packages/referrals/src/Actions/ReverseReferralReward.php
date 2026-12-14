<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\Referrals\Contracts\ReferralRewardFulfillment;
use AIArmada\Referrals\Enums\ReferralInviteStatus;
use AIArmada\Referrals\Enums\ReferralRewardStatus;
use AIArmada\Referrals\Events\ReferralRewardReversed;
use AIArmada\Referrals\Exceptions\ReferralFulfillmentException;
use AIArmada\Referrals\Models\ReferralReward;
use AIArmada\Referrals\Persistence\ReferralRewardContextMapper;
use AIArmada\Referrals\Support\ReferralDatabase;
use AIArmada\Referrals\Support\ReferralProgramGuard;
use Carbon\CarbonImmutable;
use LogicException;
use Lorisleiva\Actions\Concerns\AsAction;

final class ReverseReferralReward
{
    use AsAction;

    public function handle(ReferralReward | string $reward, string $reason): ReferralReward
    {
        $reason = mb_trim($reason);

        if ($reason === '') {
            throw new LogicException('A referral reward reversal requires a reason.');
        }

        $rewardId = $reward instanceof ReferralReward ? (string) $reward->getKey() : $reward;
        $reversed = ReferralDatabase::connection()->transaction(function () use ($rewardId, $reason): array {
            $guard = app(ReferralProgramGuard::class);
            $scopedReward = $guard->reward($rewardId);
            $invite = $guard->invite((string) $scopedReward->invite_id, true);

            if ($scopedReward->getConnection() !== ReferralDatabase::connection()
                || $invite->getConnection() !== ReferralDatabase::connection()) {
                throw new LogicException('Referral reversal requires one shared database connection.');
            }

            $lockedReward = ReferralReward::query()
                ->where('program_id', $invite->program_id)
                ->where('invite_id', $invite->getKey())
                ->whereKey($rewardId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedReward->status === ReferralRewardStatus::Reversed) {
                return ['reward' => $lockedReward, 'reversed' => false];
            }

            $metadata = $lockedReward->metadata ?? [];

            if ($lockedReward->status === ReferralRewardStatus::Fulfilled) {
                $result = app(ReferralRewardFulfillment::class)->reverse(ReferralRewardContextMapper::map($lockedReward, $invite->qualification_business_key), $reason);

                if (! $result->success) {
                    throw new ReferralFulfillmentException($result->reason ?? 'The fulfilment adapter refused the reversal.');
                }

                if ($lockedReward->external_reference !== null
                    && $result->externalReference !== null
                    && $lockedReward->external_reference !== $result->externalReference) {
                    throw new ReferralFulfillmentException('The reversal adapter returned a different external reference.');
                }

                $metadata = array_replace($metadata, $result->metadata);
            } else {
                if ($invite->verified_service_identity === null) {
                    throw new LogicException('Only fulfilled referral rewards can be reversed outside verified service reconciliation.');
                }

                $metadata['reversed_before_fulfillment'] = true;
            }

            $metadata['reversal_reason'] = $reason;
            $lockedReward->metadata = $metadata;
            $lockedReward->status = ReferralRewardStatus::Reversed;
            $lockedReward->reversed_at = CarbonImmutable::now();
            if (! $lockedReward->save()) {
                throw new LogicException('Referral reward persistence was cancelled.');
            }

            if ($invite->status === ReferralInviteStatus::Rewarded) {
                $invite->status = ReferralInviteStatus::Qualified;
                $invite->rewarded_at = null;
                if (! $invite->save()) {
                    throw new LogicException('Referral invite persistence was cancelled.');
                }
            }

            return ['reward' => $lockedReward, 'reversed' => true];
        });

        $reward = $reversed['reward']->fresh() ?? throw new LogicException('Referral reward no longer exists.');

        if ($reversed['reversed']) {
            ReferralRewardReversed::dispatch($reward);
        }

        return $reward;
    }
}
