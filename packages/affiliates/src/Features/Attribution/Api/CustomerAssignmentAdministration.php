<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

interface CustomerAssignmentAdministration
{
    /**
     * Assign a customer to an affiliate for a program scope.
     *
     * Options: expires_at (?CarbonImmutable, null = lifetime), conversion_limit
     * (?int, null = unlimited), consent (array, required when configured),
     * metadata (array).
     *
     * @param  array<string, mixed>  $options
     * @return string the assignment ID
     */
    public function assign(string $affiliateId, ?string $programId, string $customerType, string $customerId, array $options = []): string;

    public function terminate(string $assignmentId, string $reason): void;

    /**
     * Explicit reassignment: terminates the current active assignment and
     * creates a new one for the given affiliate.
     *
     * @param  array<string, mixed>  $options
     * @return string the new assignment ID
     */
    public function reassign(string $customerType, string $customerId, ?string $programId, string $affiliateId, array $options = []): string;

    public function renew(string $assignmentId, ?CarbonImmutable $expiresAt): void;
}
