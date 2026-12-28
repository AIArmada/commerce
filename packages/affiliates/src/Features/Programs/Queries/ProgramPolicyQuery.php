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
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final readonly class ProgramPolicyQuery implements ProgramPolicyReader
{
    public function effectiveAt(string $programId, CarbonImmutable $at): ?ProgramPolicySnapshot
    {
        if (! Str::isUuid($programId)) {
            return null;
        }

        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');

        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
            $program = AffiliateProgram::query()->withoutGlobalScopes()->whereKey($programId)->first();

            if ($program === null || ! $this->canReadProgram($program, $owner, $config)) {
                return null;
            }
        }

        $query = AffiliateProgramPolicyVersion::query();

        if ($config->enabled) {
            $query->withoutGlobalScope('program_owner');
        }

        $version = $query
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

        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');

        if (! $config->enabled) {
            $version = AffiliateProgramPolicyVersion::query()->find($policyVersionId);

            return $version === null ? null : ProgramPolicySnapshot::fromModel($version);
        }

        $owner = OwnerContext::resolveConfigured($config);
        OwnerContext::assertResolvedOrExplicitGlobal($owner);
        $version = AffiliateProgramPolicyVersion::query()
            ->withoutGlobalScope('program_owner')
            ->find($policyVersionId);

        if ($version === null) {
            return null;
        }

        $program = AffiliateProgram::query()->withoutGlobalScopes()->whereKey($version->program_id)->first();

        return $program !== null && $this->canReadProgram($program, $owner, $config)
            ? ProgramPolicySnapshot::fromModel($version)
            : null;
    }

    /**
     * @param  list<string>  $policyVersionIds
     * @return array<string, ProgramPolicySnapshot|null>
     */
    public function snapshotsByIds(array $policyVersionIds): array
    {
        $ids = array_values(array_unique(array_filter($policyVersionIds, static fn (string $id): bool => Str::isUuid($id))));
        $snapshots = [];

        foreach ($ids as $id) {
            $snapshots[$id] = null;
        }

        if ($ids === []) {
            return $snapshots;
        }

        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');
        $owner = null;

        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        }

        $query = AffiliateProgramPolicyVersion::query();

        if ($config->enabled) {
            $query->withoutGlobalScope('program_owner');
        }

        $versions = $query->whereIn('id', $ids)->get();
        $programs = [];
        $readable = [];

        if ($config->enabled && $versions->isNotEmpty()) {
            $programIds = $versions->pluck('program_id')->unique()->values()->all();
            $programs = AffiliateProgram::query()->withoutGlobalScopes()->whereIn('id', $programIds)->get()->keyBy('id')->all();
        }

        foreach ($versions as $version) {
            if ($config->enabled) {
                $programId = (string) $version->program_id;

                if (! array_key_exists($programId, $readable)) {
                    $program = $programs[$programId] ?? null;
                    $readable[$programId] = $program instanceof AffiliateProgram && $this->canReadProgram($program, $owner, $config);
                }

                if ($readable[$programId] !== true) {
                    continue;
                }
            }

            $snapshots[(string) $version->getKey()] = ProgramPolicySnapshot::fromModel($version);
        }

        return $snapshots;
    }

    private function canReadProgram(AffiliateProgram $program, ?Model $owner, OwnerScopeConfig $config): bool
    {
        $programOwnerType = $program->getAttribute($config->ownerTypeColumn);
        $programOwnerId = $program->getAttribute($config->ownerIdColumn);
        $programOwnerType = is_string($programOwnerType) && $programOwnerType !== '' ? $programOwnerType : null;
        $programOwnerId = $programOwnerId === null || (string) $programOwnerId === '' ? null : (string) $programOwnerId;

        if ($programOwnerType === null && $programOwnerId === null) {
            return true;
        }

        if ($programOwnerType === null || $programOwnerId === null || $owner === null) {
            return false;
        }

        if ($programOwnerType === $owner->getMorphClass() && $programOwnerId === (string) $owner->getKey()) {
            return true;
        }

        return AffiliateProgramParticipationGrant::query()
            ->withoutGlobalScope('program_owner')
            ->where('program_id', (string) $program->getKey())
            ->where('program_owner_type', $programOwnerType)
            ->where('program_owner_id', $programOwnerId)
            ->where('affiliate_owner_type', $owner->getMorphClass())
            ->where('affiliate_owner_id', (string) $owner->getKey())
            ->whereNull('revoked_at')
            ->where(static function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', CarbonImmutable::now());
            })
            ->exists();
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
