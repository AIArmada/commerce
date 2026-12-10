<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

final readonly class AffiliateCommissionEligibility
{
    public function __construct(
        public bool $eligible,
        public ?string $ownerType,
        public ?string $ownerId,
    ) {}
}
