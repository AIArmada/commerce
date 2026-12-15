<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\MerchantCorrectionEvidenceVerifier;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Referrals\Actions\Results\ReferralQualificationResult;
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
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsAction;

final class ReverseReferralReward
{
    use AsAction;

    public function handle(ReferralReward | string $reward, string $reason): ReferralReward
    {
        return $this->reverseReward($reward, $reason, false);
    }

    public function verifiedService(string $inviteId, string $scopeReference, string $externalReference, string $eventType, string $correctionReference, string $operation): ReferralQualificationResult
    {
        foreach ([$scopeReference, $externalReference, $correctionReference] as $reference) {
            if ($reference === '' || $reference !== mb_trim($reference) || mb_strlen($reference) > 120 || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
                throw new InvalidArgumentException('Verified service incentive correction requires bounded commercial references.');
            }
        }

        if (! in_array($operation, ['adjust', 'void'], true) || ! interface_exists(MerchantCorrectionEvidenceVerifier::class) || ! app()->bound(MerchantCorrectionEvidenceVerifier::class)) {
            throw new AuthorizationException('Verified service incentive reversal requires independent correction verification.');
        }

        $correction = app(MerchantCorrectionEvidenceVerifier::class)->verify($scopeReference, $externalReference, $eventType, $correctionReference, $operation);

        if ($correction === null || $correction->scopeReference !== $scopeReference || $correction->externalReference !== $externalReference
            || $correction->eventType !== $eventType || $correction->correctionReference !== $correctionReference || $correction->operation !== $operation
            || mb_trim($correction->provider) === '' || mb_trim($correction->providerCorrectionId) === ''
            || $correction->previousRevenueMinor <= 0 || $correction->newRevenueMinor < 0 || $correction->newRevenueMinor >= $correction->previousRevenueMinor
            || ($operation === 'void' && $correction->newRevenueMinor !== 0) || $correction->occurredAt > CarbonImmutable::now()) {
            throw new AuthorizationException('Verified service correction does not match a reduction in paid revenue.');
        }

        return ReferralDatabase::connection()->transaction(function () use ($inviteId, $scopeReference, $externalReference, $eventType, $correction): ReferralQualificationResult {
            $guard = app(ReferralProgramGuard::class);
            $invite = $guard->invite($inviteId, true);
            $program = $guard->program($invite->program_id);
            $owner = OwnerContext::resolveConfigured(OwnerScopeConfigFactory::fromConfig('referrals.owner'));
            OwnerContext::assertResolvedOrExplicitGlobal($owner);

            if ($program->getAttribute('owner_type') !== $owner?->getMorphClass() || $program->getAttribute('owner_id') !== ($owner === null ? null : (string) $owner->getKey())) {
                throw new AuthorizationException('Verified service incentive correction requires the exact program owner.');
            }

            if ($invite->qualification_business_key !== QualifyReferral::serviceBusinessKey($scopeReference, $externalReference, $eventType)
                || $invite->verified_service_identity !== $correction->originalIdentityKey()
                || $invite->verified_service_revenue_minor === null || $correction->previousRevenueMinor > $invite->verified_service_revenue_minor
                || $invite->verified_service_currency !== $correction->currency || $invite->qualified_at === null || $correction->occurredAt < $invite->qualified_at) {
                throw new AuthorizationException('Verified service correction does not match the original incentive.');
            }

            if (($invite->verified_service_correction_key === $correction->referenceKey() || $invite->verified_service_correction_identity === $correction->identityKey())
                && ($invite->verified_service_correction_key !== $correction->referenceKey() || $invite->verified_service_correction_identity !== $correction->identityKey()
                    || $invite->verified_service_correction_hash !== $correction->termsHash())) {
                throw new LogicException('Verified service incentive correction reference conflicts with accepted terms.');
            }

            $rewards = [];
            foreach ($invite->rewards()->orderBy('id')->get() as $reward) {
                $rewards[] = $this->reverseReward($reward, 'verified-service-revenue-reduced', true);
            }

            if ($invite->verified_service_correction_key === null) {
                $invite->refresh();
                $invite->forceFill([
                    'verified_service_correction_identity' => $correction->identityKey(),
                    'verified_service_correction_key' => $correction->referenceKey(),
                    'verified_service_correction_hash' => $correction->termsHash(),
                ]);

                if (! $invite->save()) {
                    throw new LogicException('Verified service incentive correction persistence was cancelled.');
                }
            }

            return new ReferralQualificationResult($invite->fresh() ?? throw new LogicException('Corrected invite disappeared.'), $rewards);
        });
    }

    private function reverseReward(ReferralReward | string $reward, string $reason, bool $verifiedService): ReferralReward
    {
        $reason = mb_trim($reason);

        if ($reason === '') {
            throw new LogicException('A referral reward reversal requires a reason.');
        }

        $rewardId = $reward instanceof ReferralReward ? (string) $reward->getKey() : $reward;
        $reversed = ReferralDatabase::connection()->transaction(function () use ($rewardId, $reason, $verifiedService): array {
            $guard = app(ReferralProgramGuard::class);
            $scopedReward = $guard->reward($rewardId);
            $invite = $guard->invite((string) $scopedReward->invite_id, true);

            if (($invite->verified_service_identity !== null) !== $verifiedService) {
                throw new AuthorizationException('Verified service rewards require the canonical verified correction entry point.');
            }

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
