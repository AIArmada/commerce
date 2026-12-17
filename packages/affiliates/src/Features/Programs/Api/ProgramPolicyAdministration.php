<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

use Carbon\CarbonImmutable;

interface ProgramPolicyAdministration
{
    /**
     * @param  array<string, mixed>  $terms
     * @return string the created draft policy version ID
     */
    public function createDraft(string $programId, array $terms): string;

    public function activate(string $policyVersionId, ?CarbonImmutable $effectiveFrom = null): void;

    public function accept(string $programId, string $policyVersionId, string $affiliateId, string $actorId, ?string $source = null, ?ProgramParticipationScope $participation = null): void;
}
