<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;

final readonly class ManageCustomerAssignments implements CustomerAssignmentAdministration
{
    public function assign(string $affiliateId, ?string $programId, string $customerType, string $customerId, array $options = []): string
    {
        $consent = $options['consent'] ?? null;

        if ((bool) config('affiliates.customer_attribution.require_consent', true)
            && (! is_array($consent) || $consent === [])) {
            throw new InvalidArgumentException('Customer attribution assignment requires consent evidence.');
        }

        $connection = (new AffiliateCustomerAssignment)->getConnection();

        return $connection->transaction(function () use ($affiliateId, $programId, $customerType, $customerId, $options, $consent): string {
            $existing = AffiliateCustomerAssignment::query()
                ->forOwner(includeGlobal: true)
                ->where('customer_type', $customerType)
                ->where('customer_id', $customerId)
                ->when($programId !== null, fn ($query) => $query->where('program_id', $programId), fn ($query) => $query->whereNull('program_id'))
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->isUsableAt(CarbonImmutable::now())) {
                throw new LogicException('Customer already has an active assignment; terminate or reassign explicitly.');
            }

            $assignment = new AffiliateCustomerAssignment;
            $assignment->forceFill([
                'affiliate_id' => $affiliateId,
                'program_id' => $programId,
                'customer_type' => $customerType,
                'customer_id' => $customerId,
                'status' => 'active',
                'assigned_at' => CarbonImmutable::now(),
                'expires_at' => $options['expires_at'] ?? null,
                'conversion_limit' => $options['conversion_limit'] ?? null,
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
                ->forOwner(includeGlobal: true)
                ->whereKey($assignmentId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($assignment->status === 'terminated') {
                return;
            }

            $assignment->forceFill([
                'status' => 'terminated',
                'terminated_at' => CarbonImmutable::now(),
                'termination_reason' => $reason,
            ])->save();
        }, attempts: 3);
    }

    public function reassign(string $customerType, string $customerId, ?string $programId, string $affiliateId, array $options = []): string
    {
        $connection = (new AffiliateCustomerAssignment)->getConnection();

        return $connection->transaction(function () use ($customerType, $customerId, $programId, $affiliateId, $options): string {
            $current = AffiliateCustomerAssignment::query()
                ->forOwner(includeGlobal: true)
                ->where('customer_type', $customerType)
                ->where('customer_id', $customerId)
                ->when($programId !== null, fn ($query) => $query->where('program_id', $programId), fn ($query) => $query->whereNull('program_id'))
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($current !== null) {
                $current->forceFill([
                    'status' => 'terminated',
                    'terminated_at' => CarbonImmutable::now(),
                    'termination_reason' => 'reassigned',
                ])->save();
            }

            return $this->assign($affiliateId, $programId, $customerType, $customerId, $options);
        }, attempts: 3);
    }

    public function renew(string $assignmentId, ?CarbonImmutable $expiresAt): void
    {
        $connection = (new AffiliateCustomerAssignment)->getConnection();

        $connection->transaction(function () use ($assignmentId, $expiresAt): void {
            $assignment = AffiliateCustomerAssignment::query()
                ->forOwner(includeGlobal: true)
                ->whereKey($assignmentId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($assignment->status !== 'active') {
                throw new LogicException('Only active customer assignments can be renewed.');
            }

            $assignment->forceFill(['expires_at' => $expiresAt])->save();
        }, attempts: 3);
    }
}
