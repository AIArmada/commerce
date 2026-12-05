<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Data;

final readonly class OwnedAffiliateData
{
    /** @param array<string, mixed> $identityMarker */
    public function __construct(
        public string $code,
        public string $name,
        public ?string $email,
        public string $purpose,
        public array $identityMarker,
        public ?string $description = null,
    ) {}
}
