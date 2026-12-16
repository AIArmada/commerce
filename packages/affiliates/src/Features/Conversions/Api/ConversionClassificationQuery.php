<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use Carbon\CarbonImmutable;

final readonly class ConversionClassificationQuery
{
    public function __construct(
        public ?string $ownerType,
        public ?string $ownerId,
        public string $customerType,
        public string $customerId,
        public CarbonImmutable $occurredAt,
        public string $conversionType,
        public string $eventType,
        public ?string $eventReference = null,
        public ?string $sourceEventId = null,
        public ?string $programId = null,
        public ?string $claimedRenewalOf = null,
        public ?string $claimedSubscriptionReference = null,
    ) {}
}
