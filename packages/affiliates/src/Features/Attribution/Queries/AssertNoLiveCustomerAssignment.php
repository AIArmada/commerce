<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Queries;

use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentRemovalGuard;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class AssertNoLiveCustomerAssignment implements CustomerAssignmentRemovalGuard
{
    public function hasLiveAssignments(string $affiliateId, int $connectionIdentity): bool
    {
        $connection = (new AffiliateCustomerAssignment)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity) {
            throw new LogicException('Affiliate deletion requires a shared database connection.');
        }

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('Customer assignment liveness checks require an active transaction.');
        }

        $now = CarbonImmutable::now()->utc();

        foreach (AffiliateCustomerAssignment::query()
            ->withoutOwnerScope()
            ->where('affiliate_id', $affiliateId)
            ->lazyById(100) as $assignment) {
            if ($assignment->isUsableAt($now)) {
                return true;
            }
        }

        return false;
    }

    public function assertCanRemove(string $affiliateId, int $connectionIdentity): void
    {
        if ($this->hasLiveAssignments($affiliateId, $connectionIdentity)) {
            throw ValidationException::withMessages(['affiliate' => 'An affiliate with a live customer assignment cannot be deleted.']);
        }
    }
}
