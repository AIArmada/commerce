<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

final readonly class GlobalAffiliateIdentityData
{
    /** @param array<string, mixed> $identityMarker */
    public function __construct(
        public string $code,
        public string $name,
        public string $purpose,
        public array $identityMarker,
        public int $activityCredentialTtlDays,
        public int $ownershipCapabilityTtlDays,
        public ?string $description = null,
    ) {}
}
