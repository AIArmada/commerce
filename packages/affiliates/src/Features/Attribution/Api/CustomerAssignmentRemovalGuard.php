<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use Illuminate\Database\Eloquent\Builder;

interface CustomerAssignmentRemovalGuard
{
    public function hasLiveAssignments(string $affiliateId, int $connectionIdentity): bool;

    public function assertCanRemove(string $affiliateId, int $connectionIdentity): void;

    /**
     * @param  Builder<Affiliate>  $query
     * @return Builder<Affiliate>
     */
    public function excludeAffiliatesWithLiveAssignments(Builder $query, int $connectionIdentity): Builder;
}
