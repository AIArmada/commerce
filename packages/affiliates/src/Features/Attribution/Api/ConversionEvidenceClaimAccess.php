<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface ConversionEvidenceClaimAccess
{
    public function actorReference(string $scopeReference, string $operation, ?string $claimantReference): ?string;
}
