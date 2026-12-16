<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Queries;

use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentRecord;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final readonly class ReadCustomerAssignments implements CustomerAssignmentReader
{
    public function activeFor(string $customerType, string $customerId, ?string $programId): ?CustomerAssignmentRecord
    {
        if (mb_trim($customerType) === '' || mb_trim($customerId) === '') {
            return null;
        }

        $at = CarbonImmutable::now();

        $candidates = AffiliateCustomerAssignment::query()
            ->forOwner(includeGlobal: true)
            ->where('customer_type', $customerType)
            ->where('customer_id', $customerId)
            ->where('status', 'active')
            ->where(function ($query) use ($programId): void {
                $query->whereNull('program_id');

                if ($programId !== null && $programId !== '') {
                    $query->orWhere('program_id', $programId);
                }
            })
            ->get();

        foreach ($candidates as $candidate) {
            if ($candidate->isUsableAt($at)) {
                if ($programId !== null && $programId !== '' && $candidate->program_id === $programId) {
                    return CustomerAssignmentRecord::fromModel($candidate);
                }
            }
        }

        foreach ($candidates as $candidate) {
            if ($candidate->program_id === null && $candidate->isUsableAt($at)) {
                return CustomerAssignmentRecord::fromModel($candidate);
            }
        }

        return null;
    }

    public function consume(string $assignmentId, ?CarbonImmutable $at = null): bool
    {
        if (! Str::isUuid($assignmentId)) {
            return false;
        }

        $connection = (new AffiliateCustomerAssignment)->getConnection();

        return $connection->transaction(function () use ($assignmentId, $at): bool {
            $assignment = AffiliateCustomerAssignment::query()
                ->forOwner(includeGlobal: true)
                ->whereKey($assignmentId)
                ->lockForUpdate()
                ->first();

            if ($assignment === null || ! $assignment->isUsableAt($at ?? CarbonImmutable::now())) {
                return false;
            }

            $used = (int) $assignment->conversions_used + 1;
            $attributes = ['conversions_used' => $used];

            if ($assignment->conversion_limit !== null && $used >= $assignment->conversion_limit) {
                $attributes['status'] = 'expired';
            }

            return $assignment->forceFill($attributes)->save();
        }, attempts: 3);
    }
}
