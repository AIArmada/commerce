<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Actions;

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Events\AffiliateProgramJoined;
use AIArmada\Affiliates\Events\AffiliateProgramLeft;
use AIArmada\Affiliates\Exceptions\ProgramEnrollmentDenied;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\MembershipRecord;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramTier;
use AIArmada\Affiliates\Features\Programs\Queries\ProgramEligibilityQuery;
use AIArmada\Affiliates\Features\Programs\Queries\ProgramMembershipQuery;
use AIArmada\Affiliates\Features\Programs\Queries\ProgramParticipationQuery;
use AIArmada\Affiliates\Features\Programs\Support\ProgramParticipationContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use RuntimeException;

final readonly class ManageProgramEnrollment implements ProgramEnrollment
{
    public function __construct(private ProgramMembershipQuery $memberships, private ProgramEligibilityQuery $eligibility, private Dispatcher $events) {}

    public function join(string $affiliateId, string $programId, ?ProgramParticipationScope $participation = null): MembershipRecord
    {
        $connection = (new AffiliateProgramMembership)->getConnection();

        return $connection->transaction(function () use ($affiliateId, $programId, $participation, $connection): MembershipRecord {
            $affiliate = app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id((new AffiliateProgramMembership)->getConnection()))
                ?? throw new ModelNotFoundException('Affiliate not found.');
            $grant = null;

            try {
                $program = $this->resolveProgram($programId);
            } catch (AuthorizationException $exception) {
                if ($participation === null) {
                    throw $exception;
                }

                [$grant, $program] = app(ProgramParticipationQuery::class)->lockForCreator($affiliate->reference, $programId, $participation, spl_object_id($connection));
            }

            $this->assertSharedConnection($program);

            $query = AffiliateProgramMembership::query()
                ->where('affiliate_id', $affiliateId)
                ->where('program_id', $programId);

            $existing = (clone $query)->first();

            if ($existing !== null) {
                return $this->projectExisting($existing, $grant);
            }

            if ($this->eligibility->eligibleIds($affiliate, [$program], $grant !== null) === []) {
                $existing = $query->first();

                if ($existing !== null) {
                    return $this->projectExisting($existing, $grant);
                }

                throw new ProgramEnrollmentDenied('Affiliate cannot join this program.');
            }

            $tier = AffiliateProgramTier::query()->where('program_id', $program->getKey())->orderBy('level')->withoutGlobalScope('program_owner')->first();
            $status = $program->requires_approval ? MembershipStatus::Pending : MembershipStatus::Approved;
            $now = CarbonImmutable::now();

            $create = fn (): AffiliateProgramMembership => AffiliateProgramMembership::query()->createOrFirst([
                'affiliate_id' => $affiliateId,
                'program_id' => $programId,
            ], [
                'participation_grant_id' => $grant?->id,
                'tier_id' => $tier?->id,
                'status' => $status,
                'applied_at' => $now,
                'approved_at' => $status === MembershipStatus::Approved ? $now : null,
            ]);
            $membership = $grant instanceof AffiliateProgramParticipationGrant
                ? app(ProgramParticipationContext::class)->within($grant, $create)
                : $create();

            if (! $membership->exists) {
                throw new RuntimeException('Program enrollment was cancelled.');
            }

            if ($membership->wasRecentlyCreated && $status === MembershipStatus::Approved) {
                $joined = $membership->joinReference($affiliate->reference, $program);
                $connection->afterCommit(fn () => $this->events->dispatch(new AffiliateProgramJoined($joined)));
            }

            if (! $membership->wasRecentlyCreated) {
                return $this->projectExisting($membership, $grant);
            }

            return $this->memberships->project($membership, true);
        }, attempts: 3);
    }

    public function leave(string $affiliateId, string $programId): bool
    {
        $connection = (new AffiliateProgramMembership)->getConnection();

        return $connection->transaction(function () use ($affiliateId, $programId, $connection): bool {
            $affiliate = app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id((new AffiliateProgramMembership)->getConnection()))
                ?? throw new ModelNotFoundException('Affiliate not found.');
            $membership = AffiliateProgramMembership::query()
                ->where('affiliate_id', $affiliateId)
                ->where('program_id', $programId)
                ->lockForUpdate()
                ->first();

            if ($membership === null) {
                return false;
            }

            if ($membership->participation_grant_id === null) {
                $program = $this->resolveProgram($programId);
                $this->assertSharedConnection($program);
            }

            if (! $membership->delete()) {
                throw new RuntimeException('Program relinquishment was cancelled.');
            }

            $affiliateReferenceId = $affiliate->reference->id;
            $membershipId = (string) $membership->getKey();
            $connection->afterCommit(fn () => $this->events->dispatch(new AffiliateProgramLeft($affiliateReferenceId, $programId, $membershipId)));

            return true;
        }, attempts: 3);
    }

    private function projectExisting(AffiliateProgramMembership $membership, ?AffiliateProgramParticipationGrant $grant): MembershipRecord
    {
        if ($grant !== null) {
            app(ProgramParticipationQuery::class)->assertMembershipOrigin($membership, $grant);
        } elseif ($membership->participation_grant_id !== null) {
            throw new AuthorizationException('Delegated program membership requires an active participation grant.');
        }

        return $this->memberships->project($membership);
    }

    private function resolveProgram(string $programId): AffiliateProgram
    {
        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return AffiliateProgram::query()->sharedLock()->findOrFail($programId);
        }

        $program = OwnerWriteGuard::findOrFailForOwner(
            AffiliateProgram::class,
            $programId,
            includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal,
        );

        return AffiliateProgram::query()->withoutOwnerScope()
            ->where('owner_type', $program->owner_type)
            ->where('owner_id', $program->owner_id)
            ->sharedLock()->findOrFail($programId);
    }

    private function assertSharedConnection(AffiliateProgram $program): void
    {
        $connection = (new AffiliateProgramMembership)->getConnection();

        if ($program->getConnection() !== $connection || (new AffiliateProgramTier)->getConnection() !== $connection) {
            throw new RuntimeException('Program enrollment requires a shared database connection.');
        }
    }
}
