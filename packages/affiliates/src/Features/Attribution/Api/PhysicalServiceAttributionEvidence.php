<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

final readonly class PhysicalServiceAttributionEvidence
{
    public function __construct(
        public string $scopeReference,
        public string $externalReference,
        public string $eventType,
        public string $channel,
        public string $evidenceReference,
        public bool $verified,
        public ?CarbonImmutable $engineTouchAt = null,
        public ?string $engineAttributionId = null,
        public ?string $networkClickId = null,
        public ?string $redemptionReference = null,
        public ?string $customerConfirmationReference = null,
    ) {}
}
