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
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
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

    public function hasAccepted(string $affiliateId, string $policyVersionId, ?CarbonImmutable $at = null, ?ProgramParticipationScope $participation = null): bool
    {
        if (! Str::isUuid($affiliateId) || ! Str::isUuid($policyVersionId)) {
            return false;
        }

        $identity = app(AffiliateLifecycleReader::class)->findById($affiliateId);

        if ($identity === null) {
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

        $occurrence = $at ?? CarbonImmutable::now();
        $ownerEnabled = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled;
        $delegated = $ownerEnabled && $program->owner_type !== null && $program->owner_id !== null
            && $identity->reference->ownerType !== null && $identity->reference->ownerId !== null
            && ($program->owner_type !== $identity->reference->ownerType || (string) $program->owner_id !== (string) $identity->reference->ownerId);

        if ($delegated) {
            if ($participation === null) {
                return false;
            }

            $caller = OwnerContext::resolve();

            if ($caller === null || $caller->getMorphClass() !== $identity->reference->ownerType || (string) $caller->getKey() !== (string) $identity->reference->ownerId) {
                return false;
            }

            $connection = (new AffiliateProgramMembership)->getConnection();
            $programOwner = OwnerContext::fromTypeAndId($program->owner_type, $program->owner_id);

            return $connection->transaction(function () use ($affiliateId, $at, $connection, $occurrence, $participation, $policyVersionId, $program, $programOwner): bool {
                try {
                    app(ProgramParticipationReader::class)->lockEligible(
                        $affiliateId,
                        (string) $program->getKey(),
                        $participation,
                        $occurrence,
                        spl_object_id($connection),
                    );
                } catch (AuthorizationException) {
                    return false;
                }

                $acceptance = OwnerContext::withOwner($programOwner, fn (): ?AffiliatePolicyAcceptance => AffiliatePolicyAcceptance::query()
                    ->where('policy_version_id', $policyVersionId)
                    ->where('affiliate_id', $affiliateId)
                    ->first());

                return $acceptance !== null && ! ($at !== null && $acceptance->accepted_at->greaterThan($at));
            });
        }

        $acceptance = AffiliatePolicyAcceptance::query()
            ->where('policy_version_id', $policyVersionId)
            ->where('affiliate_id', $affiliateId)
            ->first();

        if ($acceptance === null) {
            return false;
        }

        if ($at !== null && $acceptance->accepted_at->greaterThan($at)) {
            return false;
        }

        return app(ProgramMembershipReader::class)
            ->isActiveAt($affiliateId, (string) $acceptance->program_id, $occurrence);
    }
}
