<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

final readonly class ConversionEvidenceClaimRecord
{
    public function __construct(
        public string $id,
        public string $scopeReference,
        public string $externalReference,
        public string $eventType,
        public int $reportedMinor,
        public string $currency,
        public string $status,
        public int $version,
        public CarbonImmutable $responseDeadline,
        public ?CarbonImmutable $appealDeadline,
        public ?int $verifiedRevenueMinor,
        public ?string $verifiedEvidenceHash,
        public string $action,
        public string $actorReference,
        public ?string $evidenceReference,
        public ?string $reasonCode,
        public CarbonImmutable $recordedAt,
    ) {}
}
