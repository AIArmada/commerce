<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Merchant\Api;

use Carbon\CarbonImmutable;

final readonly class MerchantReferralContext
{
    /** @param array<string, string> $subIds */
    public function __construct(
        public string $linkCode,
        public CarbonImmutable $clickedAt,
        public array $subIds,
        public ?string $clickId = null,
    ) {}
}
