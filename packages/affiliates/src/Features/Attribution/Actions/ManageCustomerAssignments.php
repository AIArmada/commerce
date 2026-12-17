<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;

final readonly class ManageCustomerAssignments implements CustomerAssignmentAdministration
{
    public function assign(string $affiliateId, ?string $programId, string $customerType, string $customerId, array $options = []): string
    {
        $customerType = mb_trim($customerType);
        $customerId = mb_trim($customerId);
        $programId = $programId === null ? null : mb_trim($programId);

        if ($programId === '') {
            $programId = null;
        }

        if ($customerType === '' || $customerId === '') {
            throw new InvalidArgumentException('Customer attribution assignment requires a customer type and customer ID.');
        }

        $consent = $options['consent'] ?? null;
        $now = CarbonImmutable::now()->utc();

        if ((bool) config('affiliates.customer_attribution.require_consent', true)
            && ! AffiliateCustomerAssignment::consentIsValid($consent, $now)) {
            throw new InvalidArgumentException('Customer attribution assignment requires consent evidence.');
        }

        $conversionLimit = $options['conversion_limit'] ?? null;

        if ($conversionLimit !== null && (! is_int($conversionLimit) || $conversionLimit < 1)) {
            throw new InvalidArgumentException('Customer assignment conversion limits must be a positive integer or null.');
        }

        $expiresAt = $options['expires_at'] ?? null;

        if ($expiresAt !== null && ! $expiresAt instanceof DateTimeInterface && ! is_string($expiresAt)) {
            throw new InvalidArgumentException('Customer assignment expiry must be a date or null.');
        }

        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');
        $owner = $config->enabled ? OwnerContext::resolve() : null;
        $ownerType = $config->enabled && $owner !== null ? $owner->getMorphClass() : null;
        $ownerId = $config->enabled && $owner !== null ? (string) $owner->getKey() : null;

        $connection = (new AffiliateCustomerAssignment)->getConnection();
        $connectionIdentity = spl_object_id($connection);

        return $connection->transaction(function () use ($affiliateId, $programId, $customerType, $customerId, $options, $consent, $now, $conversionLimit, $expiresAt, $ownerType, $ownerId, $connectionIdentity): string {
            $identity = app(AffiliateProfileReader::class)->lock($affiliateId, $connectionIdentity);

            if ($identity === null
                || ! $identity->canBeAttributed
                || ! $this->sameOwner($identity->reference->ownerType, $identity->reference->ownerId, $ownerType, $ownerId)) {
                throw new InvalidArgumentException('Customer assignment affiliate is unavailable in the assignment owner scope.');
            }

            if ($programId !== null) {
                if (! app(ProgramReferenceReader::class)->existsForOwner($programId, $ownerType, $ownerId, $connectionIdentity, false)) {
                    throw new InvalidArgumentException('Customer assignment program is unavailable in the assignment owner scope.');
                }

                if (! app(ProgramMembershipReader::class)->isActiveAt($affiliateId, $programId, $now)) {
                    throw new InvalidArgumentException('Customer assignment requires an active program membership.');
                }
            }

            $existing = AffiliateCustomerAssignment::query()
                ->forOwner(includeGlobal: false)
                ->where('owner_type', $ownerType)
                ->where('owner_id', $ownerId)
                ->where('customer_type', $customerType)
                ->where('customer_id', $customerId)
                ->when($programId !== null, fn ($query) => $query->where('program_id', $programId), fn ($query) => $query->whereNull('program_id'))
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->isUsableAt($now)) {
                throw new LogicException('Customer already has an active assignment; terminate or reassign explicitly.');
            }

            if ($existing !== null && ! $existing->forceFill(['status' => 'expired'])->save()) {
                throw new LogicException('Customer assignment expiration was cancelled.');
            }

            $assignment = new AffiliateCustomerAssignment;
            $assignment->forceFill([
                'affiliate_id' => $affiliateId,
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'program_id' => $programId,
                'customer_type' => $customerType,
                'customer_id' => $customerId,
                'status' => 'active',
                'assigned_at' => $now,
                'expires_at' => $expiresAt,
                'conversion_limit' => $conversionLimit,
                'conversions_used' => 0,
                'consent' => is_array($consent) ? $consent : null,
                'metadata' => is_array($options['metadata'] ?? null) ? $options['metadata'] : null,
            ]);

            try {
                if (! $assignment->save()) {
                    throw new LogicException('Customer assignment creation was cancelled.');
                }
            } catch (QueryException $exception) {
                if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                    throw $exception;
                }

                throw new LogicException('Customer already has an active assignment; terminate or reassign explicitly.', previous: $exception);
            }

            return (string) $assignment->getKey();
        }, attempts: 3);
    }

    public function terminate(string $assignmentId, string $reason): void
    {
        $connection = (new AffiliateCustomerAssignment)->getConnection();

        $connection->transaction(function () use ($assignmentId, $reason): void {
            $assignment = AffiliateCustomerAssignment::query()
                ->forOwner(includeGlobal: false)
                ->whereKey($assignmentId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($assignment->status === 'terminated') {
                return;
            }

            if (! $assignment->forceFill([
                'status' => 'terminated',
                'terminated_at' => CarbonImmutable::now(),
                'termination_reason' => $reason,
            ])->save()) {
                throw new LogicException('Customer assignment termination was cancelled.');
            }
        }, attempts: 3);
    }

    public function reassign(string $customerType, string $customerId, ?string $programId, string $affiliateId, array $options = []): string
    {
        $customerType = mb_trim($customerType);
        $customerId = mb_trim($customerId);
        $programId = $programId === null ? null : mb_trim($programId);

        if ($programId === '') {
            $programId = null;
        }

        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');
        $owner = $config->enabled ? OwnerContext::resolve() : null;
        $ownerType = $config->enabled && $owner !== null ? $owner->getMorphClass() : null;
        $ownerId = $config->enabled && $owner !== null ? (string) $owner->getKey() : null;

        $connection = (new AffiliateCustomerAssignment)->getConnection();

        return $connection->transaction(function () use ($customerType, $customerId, $programId, $affiliateId, $options, $connection, $ownerType, $ownerId): string {
            app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id($connection));

            $current = AffiliateCustomerAssignment::query()
                ->forOwner(includeGlobal: false)
                ->where('owner_type', $ownerType)
                ->where('owner_id', $ownerId)
                ->where('customer_type', $customerType)
                ->where('customer_id', $customerId)
                ->when($programId !== null, fn ($query) => $query->where('program_id', $programId), fn ($query) => $query->whereNull('program_id'))
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($current !== null
                && ! $current->forceFill([
                    'status' => 'terminated',
                    'terminated_at' => CarbonImmutable::now(),
                    'termination_reason' => 'reassigned',
                ])->save()) {
                throw new LogicException('Customer assignment termination was cancelled.');
            }

            return $this->assign($affiliateId, $programId, $customerType, $customerId, $options);
        }, attempts: 3);
    }

    public function renew(string $assignmentId, ?CarbonImmutable $expiresAt): void
    {
        $now = CarbonImmutable::now()->utc();
        $connection = (new AffiliateCustomerAssignment)->getConnection();

        $connection->transaction(function () use ($assignmentId, $expiresAt, $connection, $now): void {
            $preview = AffiliateCustomerAssignment::query()
                ->forOwner(includeGlobal: false)
                ->whereKey($assignmentId)
                ->first();

            $identity = $preview === null
                ? null
                : app(AffiliateProfileReader::class)->lock((string) $preview->affiliate_id, spl_object_id($connection));

            $assignment = AffiliateCustomerAssignment::query()
                ->forOwner(includeGlobal: false)
                ->whereKey($assignmentId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($identity === null
                || ! $identity->canBeAttributed
                || $identity->reference->id !== (string) $assignment->affiliate_id
                || ! $this->sameOwner($identity->reference->ownerType, $identity->reference->ownerId, $assignment->owner_type, $assignment->owner_id === null ? null : (string) $assignment->owner_id)) {
                throw new LogicException('Customer assignment affiliate is unavailable in the assignment owner scope.');
            }

            if ($assignment->status !== 'active') {
                throw new LogicException('Only active customer assignments can be renewed.');
            }

            if ($assignment->program_id !== null) {
                if (! app(ProgramReferenceReader::class)->existsForOwner((string) $assignment->program_id, $assignment->owner_type, $assignment->owner_id, spl_object_id($connection), false)) {
                    throw new InvalidArgumentException('Customer assignment program is unavailable in the assignment owner scope.');
                }

                if (! app(ProgramMembershipReader::class)->isActiveAt((string) $assignment->affiliate_id, (string) $assignment->program_id, $now)) {
                    throw new InvalidArgumentException('Customer assignment requires an active program membership.');
                }
            }

            if (! $assignment->forceFill(['expires_at' => $expiresAt])->save()) {
                throw new LogicException('Customer assignment renewal was cancelled.');
            }
        }, attempts: 3);
    }

    private function sameOwner(?string $leftType, string | int | null $leftId, ?string $rightType, string | int | null $rightId): bool
    {
        return $leftType === $rightType
            && ($leftId === null ? null : (string) $leftId) === ($rightId === null ? null : (string) $rightId);
    }
}
