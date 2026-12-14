<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

final readonly class PromotionPass
{
    public function __construct(
        public string $id,
        public string $affiliateId,
        public string $programId,
        public string $scopeReference,
        public string $token,
        public CarbonImmutable $expiresAt,
    ) {}
}
