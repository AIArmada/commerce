<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

use Carbon\CarbonImmutable;

interface ProgramPolicyReader
{
    public function effectiveAt(string $programId, CarbonImmutable $at): ?ProgramPolicySnapshot;

    public function snapshotById(string $policyVersionId): ?ProgramPolicySnapshot;

    public function hasAccepted(string $affiliateId, string $policyVersionId, ?CarbonImmutable $at = null, ?ProgramParticipationScope $participation = null): bool;
}
