<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Actions;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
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
                ->where('affiliate_id', $affiliateId)
                ->where('scope_reference', $scope->scopeReference)
                ->where('agreement_reference', $scope->agreementReference)
                ->where('operator_reference', $scope->operatorReference)
                ->whereNull('revoked_at')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', CarbonImmutable::now()))
                ->first();

            if ($existing !== null) {
                if ($existing->affiliate_owner_type !== $identity->ownerType || $existing->affiliate_owner_id !== $identity->ownerId
                    || $existing->expires_at?->toIso8601String() !== $expiresAt?->toIso8601String()) {
                    throw new InvalidArgumentException('An existing grant has different immutable terms.');
                }

                return $existing->id;
            }

            return AffiliateProgramParticipationGrant::query()->create([
                'program_id' => $programId,
                'affiliate_id' => $affiliateId,
                'affiliate_owner_type' => $identity->ownerType,
                'affiliate_owner_id' => $identity->ownerId,
                'scope_reference' => $scope->scopeReference,
                'agreement_reference' => $scope->agreementReference,
                'operator_reference' => $scope->operatorReference,
                'expires_at' => $expiresAt,
            ])->id;
        }, attempts: 3);
    }

    public function revoke(string $grantId): bool
    {
        $connection = (new AffiliateProgramParticipationGrant)->getConnection();

        return $connection->transaction(function () use ($grantId): bool {
            $preview = AffiliateProgramParticipationGrant::query()->findOrFail($grantId);
            OwnerWriteGuard::findOrFailForOwner(AffiliateProgram::class, $preview->program_id, lockForUpdate: true);
            $grant = AffiliateProgramParticipationGrant::query()->lockForUpdate()->findOrFail($grantId);

            if ($grant->revoked_at !== null) {
                return false;
            }

            if (! $grant->forceFill(['revoked_at' => CarbonImmutable::now()])->save()) {
                throw new RuntimeException('Program participation revocation was cancelled.');
            }

            return true;
        }, attempts: 3);
    }
}
