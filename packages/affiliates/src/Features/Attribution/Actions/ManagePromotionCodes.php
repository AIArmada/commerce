<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Contracts\AffiliateRemovalGuard;
use AIArmada\Affiliates\Features\Attribution\Api\PromotionCodeAdministration;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliatePromotionCode;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

    public function issue(string $affiliateId, string $programId, string $scopeReference, string $code, ?CarbonImmutable $startsAt = null, ?CarbonImmutable $endsAt = null): string
    {
        $normalized = mb_strtoupper(mb_trim($code));

        if (! Str::isUuid($affiliateId) || ! Str::isUuid($programId)
            || $scopeReference === '' || mb_strlen($scopeReference) > 120
            || preg_match('/^[A-Z0-9_-]{1,64}$/D', $normalized) !== 1
            || ($startsAt !== null && $endsAt !== null && $endsAt->lt($startsAt))) {
            throw new InvalidArgumentException('Invalid affiliate promotion code identity or validity interval.');
        }

        $connection = (new AffiliatePromotionCode)->getConnection();

        return $connection->transaction(function () use ($affiliateId, $programId, $scopeReference, $normalized, $startsAt, $endsAt, $connection): string {
            $identity = spl_object_id($connection);
            $this->assertEligible($affiliateId, $programId, $identity);

            if (AffiliatePromotionCode::query()->withoutGlobalScope('affiliate_owner')->where('scope_reference', $scopeReference)->where('code', $normalized)->exists()) {
                throw new InvalidArgumentException('Promotion code is already assigned in this scope.');
            }

            $promotion = new AffiliatePromotionCode([
                'affiliate_id' => $affiliateId,
                'program_id' => $programId,
                'scope_reference' => $scopeReference,
                'code' => $normalized,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ]);

            if (! $promotion->save()) {
                throw new RuntimeException('Promotion code issuance was cancelled.');
            }

            return $promotion->id;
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

    public function lockReference(string $id, string $affiliateId, string $programId, string $scopeReference, int $connectionIdentity): bool
    {
        $this->assertConnection($connectionIdentity);

        if (! Str::isUuid($id) || ! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return false;
        }

        return AffiliatePromotionCode::query()->where('affiliate_id', $affiliateId)
            ->where('program_id', $programId)->where('scope_reference', $scopeReference)
            ->whereKey($id)->lockForUpdate()->first() !== null;
    }

    public function isActive(string $id, string $affiliateId, string $programId, string $scopeReference, string $code, CarbonImmutable $at): bool
    {
        if (! Str::isUuid($id) || ! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return false;
        }

        $connection = (new AffiliatePromotionCode)->getConnection();

        try {
            return $connection->transaction(function () use ($id, $affiliateId, $programId, $scopeReference, $code, $at, $connection): bool {
                $this->assertEligible($affiliateId, $programId, spl_object_id($connection));
                $promotion = AffiliatePromotionCode::query()->where('affiliate_id', $affiliateId)
                    ->where('program_id', $programId)->where('scope_reference', $scopeReference)
                    ->where('code', mb_strtoupper(mb_trim($code)))->sharedLock()->find($id);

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

    private function assertEligible(string $affiliateId, string $programId, int $connectionIdentity): void
    {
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
