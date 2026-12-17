<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Queries;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicySnapshot;
use AIArmada\Affiliates\Features\Programs\Models\AffiliatePolicyAcceptance;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

final readonly class ProgramPolicyQuery implements ProgramPolicyReader
{
    public function effectiveAt(string $programId, CarbonImmutable $at): ?ProgramPolicySnapshot
    {
        if (! Str::isUuid($programId)) {
            return null;
        }

        $version = AffiliateProgramPolicyVersion::query()
            ->where('program_id', $programId)
            ->whereIn('status', ['active', 'superseded'])
            ->where(function ($query) use ($at): void {
                $query->whereNull('effective_from')->orWhere('effective_from', '<=', $at);
            })
            ->where(function ($query) use ($at): void {
                $query->whereNull('effective_until')->orWhere('effective_until', '>', $at);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('version_number')
            ->first();

        return $version === null ? null : ProgramPolicySnapshot::fromModel($version);
    }

    public function snapshotById(string $policyVersionId): ?ProgramPolicySnapshot
    {
        if (! Str::isUuid($policyVersionId)) {
            return null;
        }

        $version = AffiliateProgramPolicyVersion::query()->find($policyVersionId);

        return $version === null ? null : ProgramPolicySnapshot::fromModel($version);
    }

    public function hasAccepted(string $affiliateId, string $policyVersionId, ?CarbonImmutable $at = null): bool
    {
        if (! Str::isUuid($affiliateId) || ! Str::isUuid($policyVersionId)) {
            return false;
        }

        $version = AffiliateProgramPolicyVersion::query()->withoutGlobalScopes()->whereKey($policyVersionId)->first();

        if ($version === null) {
            return false;
        }

        $program = AffiliateProgram::query()->withoutGlobalScopes()->whereKey($version->program_id)->first();

        if ($program === null) {
            return false;
        }

        $programOwner = OwnerContext::fromTypeAndId($program->owner_type, $program->owner_id);

        $acceptance = OwnerContext::withOwner($programOwner, fn (): ?AffiliatePolicyAcceptance => AffiliatePolicyAcceptance::query()
            ->where('policy_version_id', $policyVersionId)
            ->where('affiliate_id', $affiliateId)
            ->first());

        if ($acceptance === null) {
            return false;
        }

        if ($at !== null && $acceptance->accepted_at->greaterThan($at)) {
            return false;
        }

        $identity = app(AffiliateLifecycleReader::class)->findById($affiliateId);

        if ($identity === null) {
            return false;
        }

        $occurrence = $at ?? CarbonImmutable::now();
        $delegated = ($program->owner_type !== $identity->reference->ownerType)
            || (($program->owner_id === null ? null : (string) $program->owner_id) !== ($identity->reference->ownerId === null ? null : (string) $identity->reference->ownerId));

        if (! $delegated) {
            $owner = OwnerContext::fromTypeAndId($identity->reference->ownerType, $identity->reference->ownerId);

            return OwnerContext::withOwner($owner, fn (): bool => app(ProgramMembershipReader::class)
                ->isActiveAt($affiliateId, (string) $acceptance->program_id, $occurrence));
        }

        $connection = (new AffiliateProgramMembership)->getConnection();
        $affiliateOwner = OwnerContext::fromTypeAndId($identity->reference->ownerType, $identity->reference->ownerId);

        return $connection->transaction(function () use ($affiliateId, $affiliateOwner, $occurrence, $program): bool {
            $membership = OwnerContext::withOwner($affiliateOwner, fn (): ?AffiliateProgramMembership => AffiliateProgramMembership::query()
                ->where('affiliate_id', $affiliateId)
                ->where('program_id', $program->getKey())
                ->first());

            if ($membership === null || $membership->participation_grant_id === null) {
                return false;
            }

            $grant = AffiliateProgramParticipationGrant::query()
                ->withoutGlobalScope('program_owner')
                ->whereKey($membership->participation_grant_id)
                ->where('program_id', $program->getKey())
                ->where('affiliate_id', $affiliateId)
                ->first();

            if ($grant === null) {
                return false;
            }

            try {
                app(ProgramParticipationReader::class)->lockEligible(
                    $affiliateId,
                    (string) $program->getKey(),
                    new ProgramParticipationScope($grant->scope_reference, $grant->agreement_reference, $grant->operator_reference),
                    $occurrence,
                    spl_object_id($connection),
                );
            } catch (AuthorizationException) {
                return false;
            }

            return true;
        });
    }
}
