<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

final readonly class VerifiedServiceEligibility
{
    public function __construct(
        public string $identityKey,
        public string $termsHash,
        public string $route,
        public string $jurisdiction,
        public string $industry,
        public string $programApprovalReference,
        public string $fundingReference,
        public string $disclosureReference,
        public string $riskReviewReference,
        public bool $riskCleared,
        public bool $privacyApproved,
        public ?string $legalApprovalReference = null,
    ) {}
}
