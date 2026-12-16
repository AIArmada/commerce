<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Api;

use Carbon\CarbonImmutable;

interface CommissionRatePolicyReader
{
    /**
     * Capture the program's active commission rate configuration (rules,
     * volume tiers, promotions and global bounds) as immutable terms for
     * freezing into a program policy version.
     *
     * @return array<string, mixed>
     */
    public function ratePolicyForProgram(string $programId, CarbonImmutable $at): array;
}
