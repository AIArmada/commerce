<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

use Carbon\CarbonImmutable;

interface ProgramMembershipReader
{
    public function programExists(string $programId): bool;

    public function find(string $affiliateId, string $programId): ?MembershipRecord;

    public function isActiveAt(string $affiliateId, string $programId, CarbonImmutable $at): bool;

    public function lockForEligibility(string $affiliateId, string $programId, int $connectionIdentity): ?MembershipRecord;

    /** @return list<string> */
    public function programIds(string $affiliateId): array;
}
