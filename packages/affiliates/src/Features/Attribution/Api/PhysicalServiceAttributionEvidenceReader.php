<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface PhysicalServiceAttributionEvidenceReader
{
    public function read(string $scopeReference, string $externalReference, string $eventType): ?PhysicalServiceAttributionEvidence;
}
