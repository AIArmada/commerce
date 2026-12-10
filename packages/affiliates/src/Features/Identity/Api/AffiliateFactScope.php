<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

final readonly class AffiliateFactScope
{
    /** @param  list<string>  $affiliateIds */
    public function __construct(
        public string $factTable,
        public array $affiliateIds,
        public bool $matchFactOwner = true,
    ) {}
}
