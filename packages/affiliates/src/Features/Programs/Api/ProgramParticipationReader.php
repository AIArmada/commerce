<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use Carbon\CarbonImmutable;

interface ProgramParticipationReader
{
    public function eligible(string $affiliateId, string $programId, ProgramParticipationScope $scope, CarbonImmutable $occurredAt): ProgramParticipationEligibility;

    public function lockEligible(string $affiliateId, string $programId, ProgramParticipationScope $scope, CarbonImmutable $occurredAt, int $connectionIdentity): ProgramParticipationEligibility;

    public function assertAccepted(string $grantId, AffiliateLifecycleReference $affiliate, string $programId, ProgramParticipationScope $scope, CarbonImmutable $occurredAt, CarbonImmutable $acceptedAt, int $connectionIdentity): void;

    public function lockIssued(string $grantId, string $affiliateId, string $programId, CarbonImmutable $occurredAt, int $connectionIdentity): ProgramParticipationEligibility;
}
