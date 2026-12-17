<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Queries;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicySnapshot;
use AIArmada\Affiliates\Features\Programs\Models\AffiliatePolicyAcceptance;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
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

        $acceptance = AffiliatePolicyAcceptance::query()
            ->withoutGlobalScopes()
            ->where('policy_version_id', $policyVersionId)
            ->where('affiliate_id', $affiliateId)
            ->first();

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

        $owner = OwnerContext::fromTypeAndId($identity->reference->ownerType, $identity->reference->ownerId);

        return OwnerContext::withOwner($owner, fn (): bool => app(ProgramMembershipReader::class)
            ->isActiveAt($affiliateId, (string) $acceptance->program_id, $at ?? CarbonImmutable::now()));
    }
}
