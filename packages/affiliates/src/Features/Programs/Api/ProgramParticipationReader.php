<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

use Carbon\CarbonImmutable;

interface ProgramParticipationReader
{
    public function lockEligible(string $affiliateId, string $programId, ProgramParticipationScope $scope, CarbonImmutable $occurredAt, int $connectionIdentity): ProgramParticipationEligibility;

    public function lockIssued(string $grantId, string $affiliateId, string $programId, CarbonImmutable $occurredAt, int $connectionIdentity): ProgramParticipationEligibility;
}
