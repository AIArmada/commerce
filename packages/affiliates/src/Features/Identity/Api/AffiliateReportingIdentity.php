<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

final readonly class AffiliateReportingIdentity
{
    public function __construct(
        public AffiliateLifecycleReference $reference,
        public string $code,
        public string $name,
        public ?string $contactEmail,
    ) {}
}
