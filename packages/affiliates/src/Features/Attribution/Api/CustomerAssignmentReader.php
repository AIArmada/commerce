<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

interface CustomerAssignmentReader
{
    public function activeFor(string $customerType, string $customerId, ?string $programId): ?CustomerAssignmentRecord;

    public function consume(string $assignmentId, ?CarbonImmutable $at = null): bool;
}
