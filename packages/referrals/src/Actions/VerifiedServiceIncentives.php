<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\MerchantCorrectionEvidenceVerifier;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Referrals\Actions\Results\ReferralQualificationResult;
use AIArmada\Referrals\Enums\ReferralRewardStatus;
use AIArmada\Referrals\Support\ReferralDatabase;
use AIArmada\Referrals\Support\ReferralProgramGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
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
                $rewards[] = app(ReverseReferralReward::class)->handle($reward, 'verified-service-revenue-reduced');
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
}
