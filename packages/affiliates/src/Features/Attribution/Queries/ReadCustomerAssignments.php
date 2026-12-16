<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Queries;

use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentRecord;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final readonly class ReadCustomerAssignments implements CustomerAssignmentReader
{
    public function activeFor(string $customerType, string $customerId, ?string $programId, ?CarbonImmutable $at = null): ?CustomerAssignmentRecord
    {
        if (mb_trim($customerType) === '' || mb_trim($customerId) === '') {
            return null;
        }

        $when = ($at ?? CarbonImmutable::now())->utc();
        $requestedProgramId = $programId !== null && mb_trim($programId) !== '' ? mb_trim($programId) : null;

        $candidates = AffiliateCustomerAssignment::query()
            ->forOwner(includeGlobal: true)
            ->where('customer_type', $customerType)
            ->where('customer_id', $customerId)
            ->where(function ($query) use ($requestedProgramId): void {
                $query->whereNull('program_id');

                if ($requestedProgramId !== null) {
                    $query->orWhere('program_id', $requestedProgramId);
                }
            })
            ->orderByDesc('assigned_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (AffiliateCustomerAssignment $candidate): bool => $candidate->isUsableAt($when)
                && $candidate->hasValidConsentAt($when)
                && $this->authorityValid($candidate, $when, $requestedProgramId))
            ->values();

        $selected = null;

        foreach ($candidates as $candidate) {
            if ($selected === null || $this->precedes($candidate, $selected, $requestedProgramId)) {
                $selected = $candidate;
            }
        }

        return $selected === null ? null : CustomerAssignmentRecord::fromModel($selected);
    }

    public function consume(string $assignmentId, ?CarbonImmutable $at = null, ?string $programId = null): bool
    {
        if (! Str::isUuid($assignmentId)) {
            return false;
        }

        $when = ($at ?? CarbonImmutable::now())->utc();
        $requestedProgramId = $programId !== null && mb_trim($programId) !== '' ? mb_trim($programId) : null;
        $connection = (new AffiliateCustomerAssignment)->getConnection();

        return $connection->transaction(function () use ($assignmentId, $when, $requestedProgramId): bool {
            $assignment = AffiliateCustomerAssignment::query()
                ->forOwner(includeGlobal: true)
                ->whereKey($assignmentId)
                ->lockForUpdate()
                ->first();

            if ($assignment === null
                || ! $assignment->isUsableAt($when)
                || ! $assignment->hasValidConsentAt($when)
                || ! $this->authorityValid($assignment, $when, $requestedProgramId)) {
                return false;
            }

            $used = (int) $assignment->conversions_used + 1;
            $attributes = ['conversions_used' => $used];

            if ($assignment->status === 'active'
                && $assignment->conversion_limit !== null
                && $used >= $assignment->conversion_limit) {
                $attributes['status'] = 'expired';
            }

            return $assignment->forceFill($attributes)->save();
        }, attempts: 3);
    }

    private function authorityValid(AffiliateCustomerAssignment $assignment, CarbonImmutable $at, ?string $requestedProgramId): bool
    {
        $connectionIdentity = spl_object_id((new AffiliateCustomerAssignment)->getConnection());
        $identity = app(AffiliateLifecycleReader::class)->findById((string) $assignment->affiliate_id);

        if ($identity === null
            || ! $identity->canBeAttributed
            || ! $this->sameOwner(
                $identity->reference->ownerType,
                $identity->reference->ownerId,
                $assignment->owner_type,
                $assignment->owner_id === null ? null : (string) $assignment->owner_id,
            )) {
            return false;
        }

        $programIds = array_values(array_unique(array_filter(
            [$assignment->program_id, $requestedProgramId],
            static fn (mixed $programId): bool => is_string($programId) && mb_trim($programId) !== '',
        )));

        foreach ($programIds as $programId) {
            if (! app(ProgramReferenceReader::class)->existsForOwner(
                $programId,
                $assignment->owner_type,
                $assignment->owner_id === null ? null : (string) $assignment->owner_id,
                $connectionIdentity,
                false,
            )) {
                return false;
            }

            if (! app(ProgramMembershipReader::class)->isActiveAt(
                (string) $assignment->affiliate_id,
                $programId,
                $at,
            )) {
                return false;
            }
        }

        return true;
    }

    private function precedes(AffiliateCustomerAssignment $candidate, AffiliateCustomerAssignment $selected, ?string $requestedProgramId): bool
    {
        $candidateProgramRank = $requestedProgramId !== null && $candidate->program_id === $requestedProgramId ? 0 : 1;
        $selectedProgramRank = $requestedProgramId !== null && $selected->program_id === $requestedProgramId ? 0 : 1;

        if ($candidateProgramRank !== $selectedProgramRank) {
            return $candidateProgramRank < $selectedProgramRank;
        }

        $candidateOwnerRank = $candidate->owner_type === null ? 1 : 0;
        $selectedOwnerRank = $selected->owner_type === null ? 1 : 0;

        if ($candidateOwnerRank !== $selectedOwnerRank) {
            return $candidateOwnerRank < $selectedOwnerRank;
        }

        $candidateTimestamp = [$candidate->assigned_at->getTimestamp(), (int) $candidate->assigned_at->format('u')];
        $selectedTimestamp = [$selected->assigned_at->getTimestamp(), (int) $selected->assigned_at->format('u')];

        if ($candidateTimestamp !== $selectedTimestamp) {
            return $candidateTimestamp > $selectedTimestamp;
        }

        return strcmp((string) $candidate->getKey(), (string) $selected->getKey()) < 0;
    }

    private function sameOwner(?string $leftType, string | int | null $leftId, ?string $rightType, string | int | null $rightId): bool
    {
        return $leftType === $rightType
            && ($leftId === null ? null : (string) $leftId) === ($rightId === null ? null : (string) $rightId);
    }
}
