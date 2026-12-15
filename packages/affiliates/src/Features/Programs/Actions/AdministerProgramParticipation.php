<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Actions;

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
use AIArmada\Affiliates\Features\Programs\Support\ProgramParticipationContext;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class AdministerProgramParticipation implements ProgramParticipationAdministration
{
    public function issue(string $programId, string $affiliateId, ProgramParticipationScope $scope, ?CarbonImmutable $expiresAt = null): string
    {
        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled || ! Str::isUuid($programId) || ! Str::isUuid($affiliateId)) {
            throw new AuthorizationException('Delegated participation requires explicit owned program and affiliate identities.');
        }

        if ($expiresAt !== null && ! $expiresAt->isFuture()) {
            throw new InvalidArgumentException('Program participation grant expiry must be in the future.');
        }

        $connection = (new AffiliateProgramParticipationGrant)->getConnection();

        if ($connection !== (new AffiliateProgram)->getConnection()) {
            throw new LogicException('Program participation requires a shared database connection.');
        }

        return $connection->transaction(function () use ($programId, $affiliateId, $scope, $expiresAt, $connection): string {
            OwnerWriteGuard::findOrFailForOwner(AffiliateProgram::class, $programId);
            $identity = app(AffiliateLifecycleReader::class)->findById($affiliateId)?->reference;

            if ($identity === null || $identity->ownerType === null || $identity->ownerId === null) {
                throw new AuthorizationException('Program participation requires an owned canonical affiliate.');
            }

            $owner = OwnerContext::fromTypeAndIdOrFail($identity->ownerType, $identity->ownerId);
            $profile = OwnerContext::withOwner($owner, fn () => app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id($connection)));

            if ($profile === null || ! $profile->reference->matches($identity) || ! $profile->canBeAttributed) {
                throw new AuthorizationException('Program participation requires an attributable canonical affiliate.');
            }

            $program = OwnerWriteGuard::findOrFailForOwner(AffiliateProgram::class, $programId, lockForUpdate: true);

            if ($program->owner_type === null || $program->owner_id === null || ! $program->isActive()) {
                throw new AuthorizationException('Program participation requires an active owned program.');
            }

            $existing = AffiliateProgramParticipationGrant::query()
                ->where('program_id', $programId)
                ->where('program_owner_type', $program->owner_type)
                ->where('program_owner_id', $program->owner_id)
                ->where('affiliate_id', $affiliateId)
                ->where('scope_reference', $scope->scopeReference)
                ->where('agreement_reference', $scope->agreementReference)
                ->where('operator_reference', $scope->operatorReference)
                ->whereNull('revoked_at')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', CarbonImmutable::now()))
                ->first();

            if ($existing !== null) {
                if ($existing->affiliate_owner_type !== $identity->ownerType || $existing->affiliate_owner_id !== $identity->ownerId
                    || $existing->expires_at?->utc()->toIso8601String() !== $expiresAt?->utc()->toIso8601String()) {
                    throw new InvalidArgumentException('An existing grant has different immutable terms.');
                }

                return $existing->id;
            }

            $grant = AffiliateProgramParticipationGrant::query()->create([
                'program_id' => $programId,
                'program_owner_type' => $program->owner_type,
                'program_owner_id' => $program->owner_id,
                'affiliate_id' => $affiliateId,
                'affiliate_owner_type' => $identity->ownerType,
                'affiliate_owner_id' => $identity->ownerId,
                'scope_reference' => $scope->scopeReference,
                'agreement_reference' => $scope->agreementReference,
                'operator_reference' => $scope->operatorReference,
                'expires_at' => $expiresAt,
            ]);

            if (! $grant->exists) {
                throw new RuntimeException('Program participation issuance was cancelled.');
            }

            return $grant->id;
        }, attempts: 3);
    }

    public function revoke(string $grantId): bool
    {
        $connection = (new AffiliateProgramParticipationGrant)->getConnection();

        return $connection->transaction(function () use ($grantId): bool {
            $preview = AffiliateProgramParticipationGrant::query()->findOrFail($grantId);
            $program = OwnerWriteGuard::findOrFailForOwner(AffiliateProgram::class, $preview->program_id, lockForUpdate: true);
            $grant = AffiliateProgramParticipationGrant::query()->lockForUpdate()->findOrFail($grantId);

            if ($grant->program_owner_type !== $program->owner_type || $grant->program_owner_id !== $program->owner_id) {
                throw new AuthorizationException('Program participation issuing owner changed.');
            }

            if ($grant->revoked_at !== null) {
                return false;
            }

            if (! $grant->forceFill(['revoked_at' => CarbonImmutable::now()])->save()) {
                throw new RuntimeException('Program participation revocation was cancelled.');
            }

            return true;
        }, attempts: 3);
    }

    public function review(string $grantId, bool $approved, ?string $reviewedBy = null): bool
    {
        $connection = (new AffiliateProgramParticipationGrant)->getConnection();

        if ($connection !== (new AffiliateProgram)->getConnection() || $connection !== (new AffiliateProgramMembership)->getConnection()) {
            throw new LogicException('Program participation review requires a shared database connection.');
        }

        return $connection->transaction(function () use ($grantId, $approved, $reviewedBy, $connection): bool {
            $preview = AffiliateProgramParticipationGrant::query()->findOrFail($grantId);
            OwnerWriteGuard::findOrFailForOwner(AffiliateProgram::class, $preview->program_id);
            $creator = OwnerContext::fromTypeAndIdOrFail($preview->affiliate_owner_type, $preview->affiliate_owner_id);
            $affiliate = OwnerContext::withOwner($creator, fn () => app(AffiliateProfileReader::class)->lock($preview->affiliate_id, spl_object_id($connection)));

            if ($affiliate === null || $affiliate->reference->ownerType !== $preview->affiliate_owner_type
                || $affiliate->reference->ownerId !== $preview->affiliate_owner_id) {
                throw new AuthorizationException('Program participation affiliate identity changed.');
            }

            $program = OwnerWriteGuard::findOrFailForOwner(AffiliateProgram::class, $preview->program_id, lockForUpdate: true);
            $grant = AffiliateProgramParticipationGrant::query()->lockForUpdate()->findOrFail($grantId);

            if ($grant->program_owner_type !== $program->owner_type || $grant->program_owner_id !== $program->owner_id
                || $grant->revoked_at !== null || ($grant->expires_at !== null && ! $grant->expires_at->isFuture())) {
                throw new AuthorizationException('Program participation grant is no longer active.');
            }

            if ($approved && (! $program->isActive() || ! $affiliate->canBeAttributed)) {
                throw new AuthorizationException('Only active program participation can be approved.');
            }

            return OwnerContext::withOwner($creator, function () use ($grant, $program, $affiliate, $approved, $reviewedBy): bool {
                $membership = AffiliateProgramMembership::query()
                    ->where('program_id', $grant->program_id)
                    ->where('affiliate_id', $grant->affiliate_id)
                    ->whereNotNull('participation_grant_id')
                    ->lockForUpdate()->firstOrFail();

                return app(ProgramParticipationContext::class)->within($grant, fn (): bool => app(ReviewProgramMembership::class)->transition(
                    $membership,
                    $affiliate,
                    $program,
                    $approved ? MembershipStatus::Approved : MembershipStatus::Rejected,
                    $reviewedBy,
                ), $membership);
            });
        }, attempts: 3);
    }
}
