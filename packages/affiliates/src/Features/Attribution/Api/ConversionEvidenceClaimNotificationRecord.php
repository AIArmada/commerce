<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

final readonly class ConversionEvidenceClaimNotificationRecord
{
    public function __construct(
        public string $eventId,
        public string $claimId,
        public string $scopeReference,
        public int $version,
        public string $action,
        public string $status,
    ) {}
}
