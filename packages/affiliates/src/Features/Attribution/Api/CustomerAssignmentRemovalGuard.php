<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface CustomerAssignmentRemovalGuard
{
    public function assertCanRemove(string $affiliateId, int $connectionIdentity): void;
}
