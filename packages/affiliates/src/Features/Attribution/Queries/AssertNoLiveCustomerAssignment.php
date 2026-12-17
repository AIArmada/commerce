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
    public function assertCanRemove(string $affiliateId, int $connectionIdentity): void
    {
        if (spl_object_id((new AffiliateCustomerAssignment)->getConnection()) !== $connectionIdentity) {
            throw new LogicException('Affiliate deletion requires a shared database connection.');
        }

        $now = CarbonImmutable::now()->utc();

        $live = AffiliateCustomerAssignment::query()
            ->withoutOwnerScope()
            ->where('affiliate_id', $affiliateId)
            ->get()
            ->contains(fn (AffiliateCustomerAssignment $assignment): bool => $assignment->isUsableAt($now));

        if ($live) {
            throw ValidationException::withMessages(['affiliate' => 'An affiliate with a live customer assignment cannot be deleted.']);
        }
    }
}
