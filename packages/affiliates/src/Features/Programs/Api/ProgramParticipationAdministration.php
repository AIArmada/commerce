<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

use Carbon\CarbonImmutable;

interface ProgramParticipationAdministration
{
    public function issue(string $programId, string $affiliateId, ProgramParticipationScope $scope, ?CarbonImmutable $expiresAt = null): string;

    public function revoke(string $grantId): bool;

    public function review(string $grantId, bool $approved, ?string $reviewedBy = null): bool;
}
