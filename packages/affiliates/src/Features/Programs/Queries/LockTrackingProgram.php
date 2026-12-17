<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Queries;

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class LockTrackingProgram implements TrackingProgramGuard
{
    public function assertReference(string $programId, int $connectionIdentity): void
    {
        if (! Str::isUuid($programId)) {
            throw new AuthorizationException('Invalid program reference.');
        }

        $program = new AffiliateProgram;
        if (spl_object_id($program->getConnection()) !== $connectionIdentity) {
            throw new LogicException('Tracking program validation requires a shared database connection.');
        }

        $query = AffiliateProgram::query()->whereKey($programId);

        if ($query->exists()) {
            return;
        }

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled && AffiliateProgram::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($programId)
            ->whereNull($program->ownerScopeConfig()->ownerTypeColumn)
            ->whereNull($program->ownerScopeConfig()->ownerIdColumn)
            ->exists()) {
            return;
        }

        throw new AuthorizationException('Cross-tenant or missing program reference is not allowed.');
    }

    public function lockForTracking(string $programId, int $connectionIdentity): void
    {
        if (! Str::isUuid($programId)) {
            throw ValidationException::withMessages(['program_id' => 'A valid program ID is required.']);
        }

        $connection = (new AffiliateProgram)->getConnection();
        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Tracking program validation requires a shared active transaction.');
        }

        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            AffiliateProgram::query()->sharedLock()->findOrFail($programId);

            return;
        }

        $message = 'Selected program is not accessible in the current owner scope.';
        $program = OwnerWriteGuard::findOrFailForOwner(AffiliateProgram::class, $programId, includeGlobal: true, message: $message);
        $locked = AffiliateProgram::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($programId)
            ->where('owner_type', $program->owner_type)
            ->where('owner_id', $program->owner_id)
            ->sharedLock()
            ->first();

        if ($locked === null) {
            throw new AuthorizationException($message);
        }
    }

    public function lockEligibleForTracking(string $affiliateId, string $programId, int $connectionIdentity, CarbonImmutable $occurredAt, ?string $linkId = null): ?int
    {
        $connection = (new AffiliateProgram)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Tracking program eligibility requires a shared active transaction.');
        }

        if (! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            throw new AuthorizationException('Affiliate is not eligible for program tracking.');
        }

        $profile = app(AffiliateProfileReader::class)->lock($affiliateId, $connectionIdentity, includeGlobal: true);

        if ($profile === null || ! $profile->canBeAttributed) {
            throw new AuthorizationException('Program tracking requires an attributable affiliate.');
        }

        $program = AffiliateProgram::query()->withoutOwnerScope()->whereKey($programId)->sharedLock()->first();

        if ($program === null) {
            throw new AuthorizationException('Affiliate is not eligible for program tracking.');
        }

        if ($linkId !== null) {
            $link = app(TrackingLinkReader::class)->lockProgramReference($linkId, $connectionIdentity);

            if ($link === null || $link->affiliateId !== $affiliateId || $link->deactivatedAt !== null || $link->programId !== $programId) {
                throw new AuthorizationException('Affiliate is not eligible for program tracking.');
            }

            if ($link->participationGrantId !== null) {
                app(ProgramParticipationReader::class)->lockIssued($link->participationGrantId, $affiliateId, $programId, $occurredAt, $connectionIdentity);

                return $this->cookieLifetimeDays($program, $occurredAt);
            }
        }

        $membership = AffiliateProgramMembership::query()->withoutGlobalScope('affiliate_owner')
            ->where('affiliate_id', $affiliateId)->where('program_id', $programId)->sharedLock()->first();

        $this->assertEligible($profile->reference, $program, $membership, $occurredAt);

        return $this->cookieLifetimeDays($program, $occurredAt);
    }

    public function isEligibleForTracking(string $affiliateId, string $programId, CarbonImmutable $occurredAt, ?string $linkId = null): bool
    {
        if (! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return false;
        }

        $affiliate = app(AffiliateLifecycleReader::class)->findById($affiliateId);

        if ($affiliate === null || ! $affiliate->canBeAttributed) {
            return false;
        }

        if ($linkId !== null) {
            $link = app(TrackingLinkReader::class)->programReference($linkId);

            if ($link === null || $link->affiliateId !== $affiliateId || $link->deactivatedAt !== null || $link->programId !== $programId) {
                return false;
            }

            if ($link->participationGrantId !== null) {
                return $this->isDelegatedEligible($affiliateId, $programId, $link->participationGrantId, $occurredAt);
            }
        }

        $program = AffiliateProgram::query()->withoutOwnerScope()->whereKey($programId)->first();

        if ($program === null) {
            return false;
        }

        $membership = AffiliateProgramMembership::query()->withoutGlobalScope('affiliate_owner')
            ->where('affiliate_id', $affiliateId)->where('program_id', $programId)->first();

        try {
            $this->assertEligible($affiliate->reference, $program, $membership, $occurredAt);
        } catch (AuthorizationException) {
            return false;
        }

        return true;
    }

    private function isDelegatedEligible(string $affiliateId, string $programId, string $grantId, CarbonImmutable $occurredAt): bool
    {
        $program = AffiliateProgram::query()->withoutOwnerScope()->whereKey($programId)->first();

        if ($program === null || ! $program->isActive() || ! $this->programActiveAt($program, $occurredAt)) {
            return false;
        }

        $grant = AffiliateProgramParticipationGrant::query()->withoutGlobalScope('program_owner')
            ->whereKey($grantId)->where('program_id', $programId)->where('affiliate_id', $affiliateId)->first();

        $now = CarbonImmutable::now();

        if ($grant === null || $grant->created_at === null || $grant->created_at->gt($occurredAt)
            || ($grant->expires_at !== null && ! $grant->expires_at->gt($occurredAt))
            || ($grant->expires_at !== null && ! $grant->expires_at->gt($now))
            || $grant->revoked_at !== null) {
            return false;
        }

        $membership = AffiliateProgramMembership::query()->withoutGlobalScope('affiliate_owner')
            ->where('affiliate_id', $affiliateId)->where('program_id', $programId)->first();

        return $membership !== null && $membership->participation_grant_id === $grantId
            && $this->membershipApprovedAt($membership, $occurredAt)
            && ($membership->expires_at === null || $membership->expires_at->gt($now));
    }

    private function assertEligible(AffiliateLifecycleReference $reference, AffiliateProgram $program, ?AffiliateProgramMembership $membership, CarbonImmutable $occurredAt): void
    {
        if (! $this->programActiveAt($program, $occurredAt) || ! $this->ownerCompatible($program, $reference)) {
            throw new AuthorizationException('Affiliate is not eligible for program tracking.');
        }

        if ($membership !== null) {
            if ($membership->participation_grant_id !== null || ! $this->membershipApprovedAt($membership, $occurredAt)) {
                throw new AuthorizationException('Affiliate is not eligible for program tracking.');
            }

            return;
        }

        if ($program->visibility !== ProgramVisibility::Public || $program->requires_approval) {
            throw new AuthorizationException('Affiliate is not eligible for program tracking.');
        }
    }

    private function programActiveAt(AffiliateProgram $program, CarbonImmutable $occurredAt): bool
    {
        return $program->status === ProgramStatus::Active
            && ($program->starts_at === null || $program->starts_at->lessThanOrEqualTo($occurredAt))
            && ($program->ends_at === null || $program->ends_at->greaterThanOrEqualTo($occurredAt));
    }

    private function membershipApprovedAt(AffiliateProgramMembership $membership, CarbonImmutable $occurredAt): bool
    {
        return $membership->status === MembershipStatus::Approved
            && $membership->approved_at !== null
            && $membership->approved_at->lessThanOrEqualTo($occurredAt)
            && ($membership->expires_at === null || $membership->expires_at->greaterThan($occurredAt))
            && $membership->rejected_at === null
            && $membership->suspended_at === null;
    }

    private function ownerCompatible(AffiliateProgram $program, AffiliateLifecycleReference $reference): bool
    {
        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return true;
        }

        if ($program->owner_type === null && $program->owner_id === null) {
            return true;
        }

        return $reference->ownerType === $program->owner_type
            && $reference->ownerId !== null
            && (string) $reference->ownerId === (string) $program->owner_id;
    }

    private function cookieLifetimeDays(AffiliateProgram $program, CarbonImmutable $occurredAt): ?int
    {
        $policy = app(ProgramPolicyReader::class)->effectiveAt((string) $program->getKey(), $occurredAt);
        $days = $policy !== null ? $policy->cookieLifetimeDays : null;
        $days ??= $program->cookie_lifetime_days;

        return $days > 0 ? $days : null;
    }
}
