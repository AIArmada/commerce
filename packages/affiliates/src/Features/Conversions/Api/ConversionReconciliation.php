<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

interface ConversionReconciliation
{
    public function run(): int;

    /**
     * @return array<string, mixed> resolution evidence
     */
    public function resolve(string $discrepancyId, ?string $evidenceClaimId = null): array;
}
