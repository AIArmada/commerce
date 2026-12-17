<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface CustomerAssignmentRemovalGuard
{
    public function hasLiveAssignments(string $affiliateId, int $connectionIdentity): bool;

    public function assertCanRemove(string $affiliateId, int $connectionIdentity): void;
}
