<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Data;

final readonly class CommissionPayerContext
{
    public function __construct(
        public string $affiliateId,
        public ?string $programId,
        public ?string $source,
        public ?string $sourceScope,
        public ?string $externalReference,
        public ?string $conversionType,
        public string $currency,
        public ?string $ownerType,
        public ?string $ownerId,
        public ?string $acceptedLegId,
    ) {}
}
