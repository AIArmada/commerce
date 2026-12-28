<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Queries;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationEligibility;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use LogicException;

final readonly class ProgramParticipationQuery implements ProgramParticipationReader
{
    public function eligible(string $affiliateId, string $programId, ProgramParticipationScope $scope, CarbonImmutable $occurredAt): ProgramParticipationEligibility
    {
        $connection = (new AffiliateProgramMembership)->getConnection();
        $profile = app(AffiliateProfileReader::class)->find($affiliateId, spl_object_id($connection));

        if ($profile === null || ! $profile->canBeAttributed) {
            throw new AuthorizationException('Program participation requires an attributable affiliate.');
        }

        if (! Str::isUuid($programId) || $profile->reference->ownerType === null || $profile->reference->ownerId === null) {
            throw new AuthorizationException('Delegated participation requires an owned affiliate.');
        }

        $program = AffiliateProgram::query()->withoutOwnerScope()->whereKey($programId)->first();

        if ($program === null || $program->owner_type === null || $program->owner_id === null) {
            throw new AuthorizationException('Program participation requires an owned program.');
        }

        $grant = AffiliateProgramParticipationGrant::query()->withoutGlobalScope('program_owner')
            ->where('program_id', $programId)
            ->where('program_owner_type', $program->owner_type)
            ->where('program_owner_id', $program->owner_id)
            ->where('affiliate_id', $profile->reference->id)
            ->where('affiliate_owner_type', $profile->reference->ownerType)
            ->where('affiliate_owner_id', $profile->reference->ownerId)
            ->where('scope_reference', $scope->scopeReference)
            ->where('agreement_reference', $scope->agreementReference)
            ->where('operator_reference', $scope->operatorReference)
            ->whereNull('revoked_at')
            ->where(static fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $occurredAt))
            ->first();

        if ($grant === null) {
            throw new AuthorizationException('No active grant authorizes this commercial program participation.');
        }

        $membership = AffiliateProgramMembership::query()
            ->where('program_id', $programId)
            ->where('affiliate_id', $affiliateId)
            ->first();

        if ($membership === null || ! $membership->isActive() || $membership->approved_at === null
            || $membership->approved_at->gt($occurredAt)
            || ($membership->expires_at !== null && ! $membership->expires_at->greaterThan($occurredAt))
            || $grant->created_at === null || $grant->created_at->gt($occurredAt)
            || ($grant->expires_at !== null && $grant->expires_at->lte($occurredAt))) {
            throw new AuthorizationException('Program participation requires an approved membership and grant at the event occurrence.');
        }

        $this->assertMembershipOriginMatch($membership, $grant, false);
        $terms = app(ProgramReferenceQuery::class)->projectTerms($program, $occurredAt);

        if (! $program->isActive() || ! $terms->active) {
            throw new AuthorizationException('Program participation requires an active program.');
        }

        return new ProgramParticipationEligibility(
            $grant->id,
            $programId,
            $affiliateId,
            $grant->program_owner_type,
            $grant->program_owner_id,
            $terms,
            app(ProgramMembershipQuery::class)->project($membership),
            $scope,
        );
    }

    public function lockEligible(string $affiliateId, string $programId, ProgramParticipationScope $scope, CarbonImmutable $occurredAt, int $connectionIdentity): ProgramParticipationEligibility
    {
        $connection = (new AffiliateProgramMembership)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Program eligibility requires a shared active transaction.');
        }

        $profile = app(AffiliateProfileReader::class)->lock($affiliateId, $connectionIdentity);

        if ($profile === null || ! $profile->canBeAttributed) {
            throw new AuthorizationException('Program participation requires an attributable affiliate.');
        }

        [$grant, $program] = $this->lockForCreator($profile->reference, $programId, $scope, $connectionIdentity);
        $membership = AffiliateProgramMembership::query()
            ->where('program_id', $programId)
            ->where('affiliate_id', $affiliateId)
            ->sharedLock()->first();

        if ($membership === null || ! $membership->isActive() || $membership->approved_at === null
            || $membership->approved_at->gt($occurredAt)
            || ($membership->expires_at !== null && ! $membership->expires_at->greaterThan($occurredAt))
            || $grant->created_at === null || $grant->created_at->gt($occurredAt)
            || ($grant->expires_at !== null && $grant->expires_at->lte($occurredAt))) {
            throw new AuthorizationException('Program participation requires an approved membership and grant at the event occurrence.');
        }

        $this->assertMembershipOrigin($membership, $grant);
        $terms = app(ProgramReferenceQuery::class)->projectTerms($program, $occurredAt);

        if (! $program->isActive() || ! $terms->active) {
            throw new AuthorizationException('Program participation requires an active program.');
        }

        return new ProgramParticipationEligibility(
            $grant->id,
            $programId,
            $affiliateId,
            $grant->program_owner_type,
            $grant->program_owner_id,
            $terms,
            app(ProgramMembershipQuery::class)->project($membership),
            $scope,
        );
    }

    public function assertAccepted(string $grantId, AffiliateLifecycleReference $affiliate, string $programId, ProgramParticipationScope $scope, CarbonImmutable $occurredAt, CarbonImmutable $acceptedAt, int $connectionIdentity): void
    {
        $connection = (new AffiliateProgramParticipationGrant)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0
            || ! Str::isUuid($grantId) || ! Str::isUuid($programId) || $affiliate->ownerType === null || $affiliate->ownerId === null
            || $acceptedAt->lt($occurredAt) || $acceptedAt->gt(CarbonImmutable::now())) {
            throw new AuthorizationException('Accepted participation requires an exact historical grant and active shared transaction.');
        }

        $grant = AffiliateProgramParticipationGrant::query()->withoutGlobalScope('program_owner')
            ->whereKey($grantId)->where('program_id', $programId)->where('affiliate_id', $affiliate->id)
            ->where('affiliate_owner_type', $affiliate->ownerType)->where('affiliate_owner_id', $affiliate->ownerId)
            ->where('scope_reference', $scope->scopeReference)->where('agreement_reference', $scope->agreementReference)
            ->where('operator_reference', $scope->operatorReference)->sharedLock()->first();

        if ($grant === null || $grant->created_at === null || $grant->created_at->gt($occurredAt)
            || ($grant->expires_at !== null && $grant->expires_at->lte($acceptedAt))
            || ($grant->revoked_at !== null && $grant->revoked_at->lt($acceptedAt))) {
            throw new AuthorizationException('Historical participation grant does not authorize the accepted obligation.');
        }
    }

    public function lockIssued(string $grantId, string $affiliateId, string $programId, CarbonImmutable $occurredAt, int $connectionIdentity): ProgramParticipationEligibility
    {
        $connection = (new AffiliateProgramParticipationGrant)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0 || ! Str::isUuid($grantId)) {
            throw new AuthorizationException('Issued participation requires an exact grant and active shared transaction.');
        }

        $grant = AffiliateProgramParticipationGrant::query()->withoutGlobalScope('program_owner')
            ->whereKey($grantId)->where('affiliate_id', $affiliateId)->where('program_id', $programId)->first();

        if ($grant === null) {
            throw new AuthorizationException('Issued participation grant is unavailable.');
        }

        $eligible = $this->lockEligible($affiliateId, $programId, new ProgramParticipationScope($grant->scope_reference, $grant->agreement_reference, $grant->operator_reference), $occurredAt, $connectionIdentity);

        if ($eligible->grantId !== $grantId) {
            throw new AuthorizationException('Issued participation grant is no longer active.');
        }

        return $eligible;
    }

    /** @return array{AffiliateProgramParticipationGrant, AffiliateProgram} */
    public function lockForCreator(AffiliateLifecycleReference $affiliate, string $programId, ProgramParticipationScope $scope, int $connectionIdentity): array
    {
        $connection = (new AffiliateProgramParticipationGrant)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection !== (new AffiliateProgram)->getConnection() || $connection->transactionLevel() === 0) {
            throw new LogicException('Program participation requires a shared active transaction.');
        }

        if (! Str::isUuid($programId) || $affiliate->ownerType === null || $affiliate->ownerId === null) {
            throw new AuthorizationException('Delegated participation requires an owned affiliate.');
        }

        $program = AffiliateProgram::query()->withoutOwnerScope()->whereKey($programId)->sharedLock()->first();

        if ($program === null || $program->owner_type === null || $program->owner_id === null) {
            throw new AuthorizationException('Program participation requires an owned program.');
        }

        $grant = AffiliateProgramParticipationGrant::query()->withoutGlobalScope('program_owner')
            ->where('program_id', $programId)
            ->where('program_owner_type', $program->owner_type)
            ->where('program_owner_id', $program->owner_id)
            ->where('affiliate_id', $affiliate->id)
            ->where('affiliate_owner_type', $affiliate->ownerType)
            ->where('affiliate_owner_id', $affiliate->ownerId)
            ->where('scope_reference', $scope->scopeReference)
            ->where('agreement_reference', $scope->agreementReference)
            ->where('operator_reference', $scope->operatorReference)
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', CarbonImmutable::now()))
            ->sharedLock()->first();

        if ($grant === null) {
            throw new AuthorizationException('No active grant authorizes this commercial program participation.');
        }

        return [$grant, $program];
    }

    public function assertMembershipOrigin(AffiliateProgramMembership $membership, AffiliateProgramParticipationGrant $grant): void
    {
        $connection = $grant->getConnection();

        if ($membership->getConnection() !== $connection || $connection->transactionLevel() === 0) {
            throw new LogicException('Delegated membership requires a shared active transaction.');
        }

        $this->assertMembershipOriginMatch($membership, $grant, true);
    }

    private function assertMembershipOriginMatch(AffiliateProgramMembership $membership, AffiliateProgramParticipationGrant $grant, bool $lock): void
    {
        if ($membership->program_id !== $grant->program_id || $membership->affiliate_id !== $grant->affiliate_id || $membership->participation_grant_id === null) {
            throw new AuthorizationException('Delegated membership has a different program or affiliate identity.');
        }

        $origin = AffiliateProgramParticipationGrant::query()->withoutGlobalScope('program_owner')
            ->whereKey($membership->participation_grant_id)
            ->where('program_id', $grant->program_id)
            ->where('program_owner_type', $grant->program_owner_type)
            ->where('program_owner_id', $grant->program_owner_id)
            ->where('affiliate_id', $grant->affiliate_id)
            ->where('affiliate_owner_type', $grant->affiliate_owner_type)
            ->where('affiliate_owner_id', $grant->affiliate_owner_id)
            ->when($lock, static fn ($query) => $query->sharedLock())
            ->first();

        if ($origin === null) {
            throw new AuthorizationException('Delegated membership has a different originating owner identity.');
        }
    }
}
