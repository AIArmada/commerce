<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

interface ConversionEvidenceClaimDeadlines
{
    public function responseDeadline(string $scopeReference, string $submissionReference): CarbonImmutable;

    public function appealDeadline(string $scopeReference, string $claimId, string $actionReference): CarbonImmutable;
}
