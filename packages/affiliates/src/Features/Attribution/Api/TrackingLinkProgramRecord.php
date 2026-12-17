<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

final readonly class TrackingLinkProgramRecord
{
    public function __construct(
        public string $affiliateId,
        public ?string $programId,
        public ?string $participationGrantId,
    ) {}
}
