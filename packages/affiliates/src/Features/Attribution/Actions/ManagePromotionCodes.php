<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Contracts\AffiliateRemovalGuard;
use AIArmada\Affiliates\Features\Attribution\Api\PromotionCodeAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\PromotionPass;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedPromotionRedemption;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliatePromotionCode;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class ManagePromotionCodes implements AffiliateRemovalGuard, PromotionCodeAdministration
{
    public function __construct(
        private AffiliateProfileReader $profiles,
        private TrackingProgramGuard $programs,
        private ProgramReferenceReader $terms,
        private ProgramMembershipReader $memberships,
    ) {}

    public function issue(string $affiliateId, string $programId, string $scopeReference, string $code, ?CarbonImmutable $startsAt = null, ?CarbonImmutable $endsAt = null, ?string $grantId = null): string
    {
        return $this->issueCode($affiliateId, $programId, $scopeReference, $code, $startsAt, $endsAt, false, $grantId)->id;
    }

    public function issuePass(string $affiliateId, string $programId, string $scopeReference, CarbonImmutable $expiresAt, ?string $grantId = null): PromotionPass
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $expiresAt = $expiresAt->startOfSecond();

        if ($expiresAt->lte($now)) {
            throw new InvalidArgumentException('Promotion passes require a future expiration.');
        }

        $promotion = $this->issueCode($affiliateId, $programId, $scopeReference, mb_strtoupper(bin2hex(random_bytes(24))), $now, $expiresAt, true, $grantId);

        return $this->projectPass($promotion);
    }

    public function resolvePass(string $programId, string $scopeReference, string $token, CarbonImmutable $at): ?PromotionPass
    {
        if (! Str::isUuid($programId) || preg_match('/^[A-F0-9]{48}$/D', $token) !== 1) {
            return null;
        }

        $promotion = AffiliatePromotionCode::query()->where('program_id', $programId)
            ->where('scope_reference', $scopeReference)->where('code', $token)->where('single_use', true)->first();

        if ($promotion === null || ! $this->isActive($promotion->id, $promotion->affiliate_id, $programId, $scopeReference, $token, $at, $promotion->participation_grant_id)) {
            return null;
        }

        return $this->projectPass($promotion);
    }

    private function issueCode(string $affiliateId, string $programId, string $scopeReference, string $code, ?CarbonImmutable $startsAt, ?CarbonImmutable $endsAt, bool $singleUse, ?string $grantId): AffiliatePromotionCode
    {
        $normalized = mb_strtoupper(mb_trim($code));

        if (! Str::isUuid($affiliateId) || ! Str::isUuid($programId)
            || $scopeReference === '' || mb_strlen($scopeReference) > 120
            || preg_match('/^[A-Z0-9_-]{1,64}$/D', $normalized) !== 1
            || ($startsAt !== null && $endsAt !== null && $endsAt->lt($startsAt))) {
            throw new InvalidArgumentException('Invalid affiliate promotion code identity or validity interval.');
        }

        $connection = (new AffiliatePromotionCode)->getConnection();

        return $connection->transaction(function () use ($affiliateId, $programId, $scopeReference, $normalized, $startsAt, $endsAt, $singleUse, $connection, $grantId): AffiliatePromotionCode {
            $identity = spl_object_id($connection);
            $this->assertEligible($affiliateId, $programId, $identity, $grantId, $scopeReference, CarbonImmutable::now());

            if (AffiliatePromotionCode::query()->withoutGlobalScope('affiliate_owner')->where('scope_reference', $scopeReference)->where('code', $normalized)->exists()) {
                throw new InvalidArgumentException('Promotion code is already assigned in this scope.');
            }

            $promotion = new AffiliatePromotionCode([
                'affiliate_id' => $affiliateId,
                'program_id' => $programId,
                'scope_reference' => $scopeReference,
                'code' => $normalized,
                'single_use' => $singleUse,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ]);

            $promotion->forceFill(['participation_grant_id' => $grantId]);

            if (! $promotion->save()) {
                throw new RuntimeException('Promotion code issuance was cancelled.');
            }

            return $promotion;
        }, attempts: 3);
    }

    public function revoke(string $id, string $affiliateId, string $programId, string $scopeReference): void
    {
        $connection = (new AffiliatePromotionCode)->getConnection();

        $connection->transaction(function () use ($id, $affiliateId, $programId, $scopeReference, $connection): void {
            if ($this->profiles->lock($affiliateId, spl_object_id($connection)) === null) {
                throw new InvalidArgumentException('Affiliate profile is unavailable.');
            }

            $promotion = AffiliatePromotionCode::query()->where('affiliate_id', $affiliateId)
                ->where('program_id', $programId)->where('scope_reference', $scopeReference)
                ->lockForUpdate()->findOrFail($id);

            if ($promotion->revoked_at === null && ! $promotion->update(['revoked_at' => CarbonImmutable::now()])) {
                throw new RuntimeException('Promotion code revocation was cancelled.');
            }
        }, attempts: 3);
    }

    public function claimVerifiedRedemption(VerifiedPromotionRedemption $evidence, int $connectionIdentity, ?string $grantId = null): void
    {
        $this->assertConnection($connectionIdentity);
        $connection = (new AffiliatePromotionCode)->getConnection();

        if ($connection->transactionLevel() === 0
            || ! Str::isUuid($evidence->promotionCodeId) || ! Str::isUuid($evidence->affiliateId) || ! Str::isUuid($evidence->programId)
            || mb_trim($evidence->scopeReference) === '' || mb_trim($evidence->externalReference) === '' || mb_trim($evidence->eventType) === ''
            || mb_trim($evidence->provider) === '' || mb_trim($evidence->providerRedemptionId) === ''
            || $evidence->revenueMinor < 0 || preg_match('/^[A-Z]{3}$/D', $evidence->currency) !== 1
            || mb_trim($evidence->evidenceReference) === '' || mb_strlen($evidence->evidenceReference) > 120
            || $evidence->redeemedAt->gt($evidence->occurredAt)) {
            throw new InvalidArgumentException('Promotion redemption requires verified event identity and a shared active transaction.');
        }

        $query = AffiliatePromotionCode::query()->where('affiliate_id', $evidence->affiliateId)
            ->where('program_id', $evidence->programId)->where('scope_reference', $evidence->scopeReference)->where('participation_grant_id', $grantId);
        $preview = (clone $query)->findOrFail($evidence->promotionCodeId);
        $this->assertEligible($evidence->affiliateId, $evidence->programId, $connectionIdentity, $preview->participation_grant_id, $evidence->scopeReference, $evidence->redeemedAt);

        $promotion = $query->lockForUpdate()->findOrFail($evidence->promotionCodeId);

        if ($promotion->participation_grant_id !== $preview->participation_grant_id) {
            throw new InvalidArgumentException('Promotion code issuing grant changed.');
        }

        if (! $promotion->single_use) {
            if (! $promotion->isActiveAt($evidence->redeemedAt)) {
                throw new InvalidArgumentException('Promotion code is not active.');
            }

            return;
        }

        $eventKey = self::eventKey($evidence->scopeReference, $evidence->externalReference, $evidence->eventType);
        $redemptionKey = hash('sha256', json_encode([$evidence->provider, $evidence->providerRedemptionId], JSON_THROW_ON_ERROR));

        $terms = [
            'revenue_minor' => $evidence->revenueMinor,
            'currency' => $evidence->currency,
            'occurred_at' => $evidence->occurredAt->utc()->startOfSecond()->toIso8601String(),
            'redeemed_at' => $evidence->redeemedAt->utc()->startOfSecond()->toIso8601String(),
            'evidence_reference' => $evidence->evidenceReference,
        ];

        if ($promotion->claimed_event_key !== null) {
            $recorded = $promotion->claimed_terms;

            if ($promotion->claimed_event_key !== $eventKey || $promotion->claimed_redemption_key !== $redemptionKey
                || $recorded === null || array_diff_assoc($terms, $recorded) !== [] || array_diff_assoc($recorded, $terms) !== []) {
                throw new InvalidArgumentException('Promotion pass has already been claimed.');
            }

            return;
        }

        if (! $promotion->isActiveAt($evidence->redeemedAt)) {
            throw new InvalidArgumentException('Promotion pass is not active.');
        }

        try {
            if (! $promotion->forceFill(['claimed_event_key' => $eventKey, 'claimed_redemption_key' => $redemptionKey, 'claimed_terms' => $terms])->save()) {
                throw new RuntimeException('Promotion pass claim was cancelled.');
            }
        } catch (QueryException $exception) {
            if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                throw $exception;
            }

            throw new InvalidArgumentException('Promotion pass event or redemption was already claimed.', previous: $exception);
        }
    }

    public function lockForConversion(string $id, string $affiliateId, string $programId, string $scopeReference, string $externalReference, string $eventType, int $revenueMinor, string $currency, CarbonImmutable $occurredAt, string $postingKey, int $connectionIdentity, ?string $grantId = null): bool
    {
        $this->assertConnection($connectionIdentity);

        if (! Str::isUuid($id) || ! Str::isUuid($affiliateId) || ! Str::isUuid($programId)
            || (new AffiliatePromotionCode)->getConnection()->transactionLevel() === 0) {
            return false;
        }

        $promotion = AffiliatePromotionCode::query()->where('affiliate_id', $affiliateId)
            ->where('program_id', $programId)->where('scope_reference', $scopeReference)
            ->where('participation_grant_id', $grantId)->whereKey($id)->lockForUpdate()->first();

        if ($promotion === null) {
            return false;
        }

        if (! $promotion->single_use) {
            return true;
        }

        $terms = $promotion->claimed_terms;

        if ($promotion->claimed_event_key !== self::eventKey($scopeReference, $externalReference, $eventType)
            || $terms === null || $terms['revenue_minor'] !== $revenueMinor || $terms['currency'] !== mb_strtoupper($currency)
            || $terms['occurred_at'] !== $occurredAt->utc()->startOfSecond()->toIso8601String()) {
            return false;
        }

        if ($promotion->posting_key !== null) {
            return $promotion->posting_key === $postingKey;
        }

        if (! $promotion->forceFill(['posting_key' => $postingKey])->save()) {
            throw new RuntimeException('Promotion pass posting reservation was cancelled.');
        }

        return true;
    }

    private static function eventKey(string $scopeReference, string $externalReference, string $eventType): string
    {
        return hash('sha256', json_encode([$scopeReference, $externalReference, $eventType], JSON_THROW_ON_ERROR));
    }

    private function projectPass(AffiliatePromotionCode $promotion): PromotionPass
    {
        return new PromotionPass(
            $promotion->id,
            $promotion->affiliate_id,
            $promotion->program_id,
            $promotion->scope_reference,
            $promotion->code,
            $promotion->ends_at ?? throw new LogicException('A promotion pass must expire.'),
        );
    }

    public function isActive(string $id, string $affiliateId, string $programId, string $scopeReference, string $code, CarbonImmutable $at, ?string $grantId = null): bool
    {
        if (! Str::isUuid($id) || ! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return false;
        }

        $connection = (new AffiliatePromotionCode)->getConnection();

        try {
            return $connection->transaction(function () use ($id, $affiliateId, $programId, $scopeReference, $code, $at, $connection, $grantId): bool {
                $this->assertEligible($affiliateId, $programId, spl_object_id($connection), $grantId, $scopeReference, $at);
                $promotion = AffiliatePromotionCode::query()->where('affiliate_id', $affiliateId)
                    ->where('program_id', $programId)->where('scope_reference', $scopeReference)
                    ->where('code', mb_strtoupper(mb_trim($code)))->where('participation_grant_id', $grantId)->sharedLock()->find($id);

                return $promotion !== null && $promotion->isActiveAt($at);
            });
        } catch (AuthorizationException | InvalidArgumentException | ModelNotFoundException) {
            return false;
        }
    }

    public function assertCanRemove(string $affiliateId, int $connectionInstanceId): void
    {
        $this->assertConnection($connectionInstanceId);

        if (AffiliatePromotionCode::query()->withoutGlobalScope('affiliate_owner')->where('affiliate_id', $affiliateId)->exists()) {
            throw ValidationException::withMessages(['affiliate' => 'An affiliate with issued promotion codes cannot be deleted.']);
        }
    }

    public function assertProgramCanBeRemoved(string $programId, int $connectionIdentity): void
    {
        $this->assertConnection($connectionIdentity);

        if (AffiliatePromotionCode::query()->withoutGlobalScope('affiliate_owner')->where('program_id', $programId)->exists()) {
            throw ValidationException::withMessages(['program' => 'A program with issued promotion codes cannot be deleted.']);
        }
    }

    private function assertConnection(int $connectionIdentity): void
    {
        if (spl_object_id((new AffiliatePromotionCode)->getConnection()) !== $connectionIdentity) {
            throw new LogicException('Promotion code administration requires a shared database connection.');
        }
    }

    private function assertEligible(string $affiliateId, string $programId, int $connectionIdentity, ?string $grantId, string $scopeReference, CarbonImmutable $at): void
    {
        if ($grantId !== null) {
            $eligible = app(ProgramParticipationReader::class)->lockIssued($grantId, $affiliateId, $programId, $at, $connectionIdentity);

            if ($eligible->scope->scopeReference !== $scopeReference) {
                throw new AuthorizationException('Promotion code scope does not match the active grant.');
            }

            return;
        }

        $now = CarbonImmutable::now();
        $profile = $this->profiles->lock($affiliateId, $connectionIdentity);
        $this->programs->lockForTracking($programId, $connectionIdentity);
        $terms = $this->terms->commissionTerms($programId, $connectionIdentity, $now);
        $membership = $this->memberships->lockForEligibility($affiliateId, $programId, $connectionIdentity);

        if ($profile === null || ! $profile->canBeAttributed || ! $terms->active || $membership === null
            || ! $membership->active || $membership->approvedAt === null
            || CarbonImmutable::parse($membership->approvedAt)->gt($now)) {
            throw new InvalidArgumentException('Promotion code requires an active affiliate, program and approved membership.');
        }
    }
}
