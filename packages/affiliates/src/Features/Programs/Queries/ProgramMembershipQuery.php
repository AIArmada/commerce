<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Queries;

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Features\Programs\Api\MembershipRecord;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

final readonly class ProgramMembershipQuery implements ProgramMembershipReader
{
    public function programExists(string $programId): bool
    {
        return Str::isUuid($programId) && AffiliateProgram::query()
            ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
            ->whereKey($programId)
            ->exists();
    }

    public function find(string $affiliateId, string $programId): ?MembershipRecord
    {
        if (! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return null;
        }

        $membership = AffiliateProgramMembership::query()
            ->where('affiliate_id', $affiliateId)
            ->where('program_id', $programId)
            ->whereIn('program_id', AffiliateProgram::query()
                ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
                ->select('id'))
            ->first();

        return $membership === null ? null : $this->project($membership);
    }

    public function isActiveAt(string $affiliateId, string $programId, CarbonImmutable $at): bool
    {
        if (! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return false;
        }

        $membership = AffiliateProgramMembership::query()
            ->where('affiliate_id', $affiliateId)
            ->where('program_id', $programId)
            ->whereIn('program_id', AffiliateProgram::query()
                ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
                ->select('id'))
            ->first();

        if ($membership === null
            || $membership->status !== MembershipStatus::Approved
            || ($membership->approved_at !== null && $membership->approved_at->greaterThan($at))
            || ($membership->expires_at !== null && ! $membership->expires_at->greaterThan($at))
            || $membership->rejected_at !== null
            || $membership->suspended_at !== null) {
            return false;
        }

        return true;
    }

    public function lockForEligibility(string $affiliateId, string $programId, int $connectionIdentity): ?MembershipRecord
    {
        $connection = (new AffiliateProgramMembership)->getConnection();
        if (spl_object_id($connection) !== $connectionIdentity || (new AffiliateProgram)->getConnection() !== $connection || $connection->transactionLevel() === 0) {
            throw new LogicException('Program membership eligibility requires a shared active transaction.');
        }

        if (! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return null;
        }

        $membership = AffiliateProgramMembership::query()
            ->where('affiliate_id', $affiliateId)
            ->where('program_id', $programId)
            ->whereIn('program_id', AffiliateProgram::query()
                ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
                ->select('id'))
            ->sharedLock()
            ->first();

        return $membership === null ? null : $this->project($membership);
    }

    public function programIds(string $affiliateId): array
    {
        if (! Str::isUuid($affiliateId)) {
            return [];
        }

        return array_values(AffiliateProgramMembership::query()
            ->where('affiliate_id', $affiliateId)
            ->whereIn('program_id', AffiliateProgram::query()
                ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
                ->select('id'))
            ->orderBy('program_id')
            ->pluck('program_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function project(AffiliateProgramMembership $membership, bool $created = false): MembershipRecord
    {
        return new MembershipRecord(
            id: (string) $membership->getKey(),
            affiliateId: $membership->affiliate_id,
            programId: $membership->program_id,
            tierId: $membership->tier_id,
            status: $membership->status->value,
            appliedAt: $membership->applied_at->toIso8601String(),
            approvedAt: $membership->approved_at?->toIso8601String(),
            active: $membership->isActive(),
            created: $created,
        );
    }
}
