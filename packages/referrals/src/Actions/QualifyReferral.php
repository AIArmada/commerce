<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityClaims;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedServiceAuthorization;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Referrals\Actions\Results\ReferralQualificationResult;
use AIArmada\Referrals\Contracts\VerifiedServiceIncentiveAuthorization;
use AIArmada\Referrals\Enums\ReferralInviteStatus;
use AIArmada\Referrals\Enums\ReferralRewardSide;
use AIArmada\Referrals\Enums\ReferralRewardStatus;
use AIArmada\Referrals\Events\ReferralQualified;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Models\ReferralProgram;
use AIArmada\Referrals\Models\ReferralReward;
use AIArmada\Referrals\Support\ReferralDatabase;
use AIArmada\Referrals\Support\ReferralProgramGuard;
use AIArmada\Referrals\Support\ReferralRewardSpecValidator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsAction;

final class QualifyReferral
{
    use AsAction;

    public function handle(
        ReferralInvite | string $inviteOrToken,
        string $businessKey,
        ?CarbonImmutable $occurredAt = null,
    ): ReferralQualificationResult {
        return $this->qualify($inviteOrToken, $businessKey, $occurredAt, null);
    }

    public function verifiedService(string $inviteId, string $scopeReference, string $externalReference, string $eventType): ReferralQualificationResult
    {
        foreach ([$scopeReference, $externalReference] as $reference) {
            if ($reference === '' || $reference !== mb_trim($reference) || mb_strlen($reference) > 120 || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
                throw new InvalidArgumentException('Verified service incentive requires bounded commercial references.');
            }
        }

        if (! interface_exists(MerchantEventEvidenceVerifier::class) || ! app()->bound(MerchantEventEvidenceVerifier::class)) {
            throw new AuthorizationException('Verified service incentives require an independent payment verifier.');
        }

        $event = app(MerchantEventEvidenceVerifier::class)->verify($scopeReference, $externalReference, $eventType);

        if ($event === null || ! VerifiedMerchantEvent::isPaidServiceType($eventType)
            || $event->scopeReference !== $scopeReference || $event->externalReference !== $externalReference || $event->eventType !== $eventType
            || $event->localOrderId !== null || $event->revenueMinor <= 0 || $event->occurredAt > CarbonImmutable::now()
            || mb_trim($event->provider) === '' || mb_trim($event->providerEventId) === ''
            || preg_match('/^[A-Z]{3}$/D', $event->currency) !== 1) {
            throw new AuthorizationException('Verified service incentive evidence does not match the paid event.');
        }

        $event->assertAllocation();

        return $this->qualify($inviteId, self::serviceBusinessKey($scopeReference, $externalReference, $eventType), $event->occurredAt, $event);
    }

    public static function serviceBusinessKey(string $scopeReference, string $externalReference, string $eventType): string
    {
        return 'verified-service-incentive:' . hash('sha256', json_encode([$scopeReference, $externalReference, $eventType], JSON_THROW_ON_ERROR));
    }

    private function qualify(ReferralInvite | string $inviteOrToken, string $businessKey, ?CarbonImmutable $occurredAt, ?VerifiedMerchantEvent $service): ReferralQualificationResult
    {
        $businessKey = mb_trim($businessKey);

        if ($businessKey === '' || mb_strlen($businessKey) > 191) {
            throw new InvalidArgumentException('Referral qualification business keys must contain 1 to 191 characters.');
        }

        $at = ($occurredAt ?? CarbonImmutable::now())->toImmutable();
        $guard = app(ReferralProgramGuard::class);
        $inviteId = $inviteOrToken instanceof ReferralInvite
            ? (string) $inviteOrToken->getKey()
            : null;

        $result = ReferralDatabase::connection()->transaction(function () use ($inviteOrToken, $businessKey, $at, $guard, $inviteId, $service): array {
            $resolvedInvite = $inviteId !== null
                ? $guard->invite($inviteId)
                : $guard->inviteFromIdOrToken((string) $inviteOrToken);
            $program = $guard->program((string) $resolvedInvite->program_id, true);
            $invite = ReferralInvite::query()
                ->where('program_id', $program->getKey())
                ->whereKey($resolvedInvite->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($service !== null) {
                $owner = OwnerContext::resolveConfigured(OwnerScopeConfigFactory::fromConfig('referrals.owner'));
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                if ($program->getAttribute('owner_type') !== $owner?->getMorphClass() || $program->getAttribute('owner_id') !== ($owner === null ? null : (string) $owner->getKey())) {
                    throw new AuthorizationException('Verified service incentives require the exact program owner.');
                }
            }

            if ($service === null && ($program->qualifier_outcome === 'verified_service_paid'
                || $invite->verified_service_identity !== null || str_starts_with($businessKey, 'verified-service-incentive:'))) {
                throw new AuthorizationException('Paid service qualification requires the verified incentive entry point.');
            }

            if (in_array($invite->status, [ReferralInviteStatus::Qualified, ReferralInviteStatus::Rewarded], true)) {
                if ($service !== null && ($invite->qualification_business_key !== $businessKey
                    || $invite->verified_service_identity !== $service->identityKey() || $invite->verified_service_terms !== $service->identityTermsHash())) {
                    throw new LogicException('Referral qualification is already bound to a different verified event.');
                }

                return [
                    'result' => $this->storedResult($invite),
                    'qualified' => false,
                ];
            }

            if ($invite->status !== ReferralInviteStatus::Accepted) {
                throw new LogicException('Only accepted referral invites can qualify.');
            }

            if ($invite->isExpiredAt($at)) {
                throw new LogicException('An expired referral invite cannot qualify.');
            }

            if ($invite->accepted_at === null || $at->lessThan($invite->accepted_at)) {
                throw new LogicException('A referral cannot qualify before the invite was accepted.');
            }

            $acceptedBy = $invite->acceptedBy;

            if (! $acceptedBy instanceof Model
                || $acceptedBy->getMorphClass() !== $invite->accepted_by_type
                || (string) $acceptedBy->getKey() !== (string) $invite->accepted_by_id) {
                throw new LogicException('The accepted invitee identity is no longer available.');
            }

            $usedBusinessKey = ReferralInvite::query()
                ->where('qualification_business_key', $businessKey)
                ->where('id', '!=', $invite->getKey())
                ->exists();

            if ($usedBusinessKey) {
                throw new LogicException('The qualification business key is already assigned to another referral.');
            }

            if ($program->max_qualified_per_referrer_per_month !== null) {
                $monthStart = $at->startOfMonth();
                $monthEnd = $at->endOfMonth();
                $qualifiedCount = ReferralInvite::query()
                    ->where('program_id', $program->getKey())
                    ->where('referrer_type', $invite->referrer_type)
                    ->where('referrer_id', $invite->referrer_id)
                    ->whereIn('status', [ReferralInviteStatus::Qualified->value, ReferralInviteStatus::Rewarded->value])
                    ->whereBetween('qualified_at', [$monthStart, $monthEnd])
                    ->count();

                if ($qualifiedCount >= $program->max_qualified_per_referrer_per_month) {
                    throw new LogicException('The referrer has reached the monthly qualification cap.');
                }
            }

            $rewards = [];
            $referrerSpec = app(ReferralRewardSpecValidator::class)
                ->validate($program->referrer_reward, $program->currency);
            $refereeSpec = app(ReferralRewardSpecValidator::class)
                ->validate($program->referee_reward, $program->currency);

            if ($service !== null) {
                if ($program->qualifier_outcome !== 'verified_service_paid' || ! $program->isActiveAt($at) || $program->currency !== $service->currency
                    || ($referrerSpec === null && $refereeSpec === null)
                    || ($referrerSpec !== null && ! in_array($referrerSpec['driver'], ['reward_points', 'voucher'], true))
                    || ($refereeSpec !== null && ! in_array($refereeSpec['driver'], ['reward_points', 'voucher'], true))
                    || ($invite->referrer_type === $invite->accepted_by_type && $invite->referrer_id === $invite->accepted_by_id)) {
                    throw new AuthorizationException('Verified service incentives require an active noncash program and distinct participants.');
                }

                foreach ([$referrerSpec, $refereeSpec] as $spec) {
                    if (($spec['driver'] ?? null) === 'reward_points' && (! is_string($spec['family_key'] ?? null) || mb_trim($spec['family_key']) === '')) {
                        throw new AuthorizationException('Verified service points require an explicit Rewards family.');
                    }
                }

                $terms = hash('sha256', json_encode([
                    $program->id, $invite->id, $invite->referrer_type, $invite->referrer_id,
                    $invite->accepted_by_type, $invite->accepted_by_id, $program->currency, $referrerSpec, $refereeSpec,
                ], JSON_THROW_ON_ERROR));
                $eligibility = app()->bound(VerifiedServiceAuthorization::class)
                    ? app(VerifiedServiceAuthorization::class)->approvalReference($service, 'incentive')
                    : null;
                $grant = app()->bound(VerifiedServiceIncentiveAuthorization::class)
                    ? app(VerifiedServiceIncentiveAuthorization::class)->approvalReference($service, $invite->id, $program->id, $terms)
                    : null;

                foreach ([$eligibility, $grant] as $approval) {
                    if ($approval === null || $approval === '' || $approval !== mb_trim($approval) || mb_strlen($approval) > 191
                        || preg_match('/[\x00-\x1F\x7F]/', $approval) === 1) {
                        throw new AuthorizationException('Verified service incentives require separate eligibility and frozen grant approval.');
                    }
                }

                $claims = app(MerchantEventIdentityClaims::class);
                $claims->assertSharedTransaction(spl_object_id(ReferralDatabase::connection()));
                $claims->assertOrClaim($service);
                $invite->forceFill([
                    'verified_service_identity' => $service->identityKey(),
                    'verified_service_terms' => $service->identityTermsHash(),
                    'verified_service_revenue_minor' => $service->revenueMinor,
                    'verified_service_currency' => $service->currency,
                    'verified_service_approval_hash' => hash('sha256', json_encode([$eligibility, $grant, $terms, $service->identityTermsHash()], JSON_THROW_ON_ERROR)),
                ]);
            }

            if ($referrerSpec !== null) {
                $rewards[] = $this->createReward(
                    $invite,
                    $program,
                    ReferralRewardSide::Referrer,
                    $invite->referrer_type,
                    $invite->referrer_id,
                    $referrerSpec,
                );
            }

            if ($refereeSpec !== null) {
                $rewards[] = $this->createReward(
                    $invite,
                    $program,
                    ReferralRewardSide::Referee,
                    $invite->accepted_by_type,
                    $invite->accepted_by_id,
                    $refereeSpec,
                );
            }

            $invite->forceFill([
                'qualification_business_key' => $businessKey,
                'qualified_at' => $at,
                'status' => ReferralInviteStatus::Qualified,
            ]);
            if (! $invite->save()) {
                throw new LogicException('Referral invite persistence was cancelled.');
            }

            return [
                'result' => new ReferralQualificationResult($invite, $rewards),
                'qualified' => true,
            ];
        });

        if ($result['qualified']) {
            ReferralQualified::dispatch($result['result']->invite->fresh() ?? throw new LogicException('Qualified referral invite no longer exists.'), $result['result']->rewards);
        }

        return $result['result'];
    }

    /** @param array<string, mixed> $spec */
    private function createReward(
        ReferralInvite $invite,
        ReferralProgram $program,
        ReferralRewardSide $side,
        ?string $beneficiaryType,
        ?string $beneficiaryId,
        array $spec,
    ): ReferralReward {
        if ($beneficiaryType === null || $beneficiaryId === null) {
            throw new LogicException(sprintf('The %s reward requires a beneficiary morph.', $side->value));
        }

        $reward = new ReferralReward;
        $reward->forceFill([
            'invite_id' => $invite->getKey(),
            'program_id' => $program->getKey(),
            'side' => $side,
            'beneficiary_type' => $beneficiaryType,
            'beneficiary_id' => $beneficiaryId,
            'driver' => $spec['driver'],
            'amount_minor' => $spec['amount_minor'] ?? null,
            'points' => $spec['points'] ?? null,
            'currency' => $spec['currency'] ?? (($spec['amount_minor'] ?? null) !== null ? $program->currency : null),
            'spec' => $spec,
            'status' => ReferralRewardStatus::Pending,
            'idempotency_key' => hash('sha256', 'referrals:reward:' . $invite->getKey() . ':' . $side->value),
        ]);
        if (! $reward->save()) {
            throw new LogicException('Referral reward persistence was cancelled.');
        }

        return $reward;
    }

    private function storedResult(ReferralInvite $invite): ReferralQualificationResult
    {
        /** @var list<ReferralReward> $rewards */
        $rewards = $invite->rewards()->orderBy('side')->get()->all();

        return new ReferralQualificationResult($invite, $rewards);
    }
}
