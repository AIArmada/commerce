<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

final readonly class TrackingLinkProgramRecord
{
    public function __construct(
        public string $affiliateId,
        public ?string $programId,
        public ?string $participationGrantId,
        public ?CarbonImmutable $deactivatedAt,
        public ?string $externalReferralParameter,
    ) {}
}
