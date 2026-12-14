<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use Carbon\CarbonImmutable;

interface ManagedPromotionCodes
{
    public function issue(string $affiliateId, string $programId, string $siteId, string $code, ?CarbonImmutable $startsAt, ?CarbonImmutable $endsAt, int $connectionIdentity): string;

    public function revoke(string $id, string $affiliateId, string $programId, string $siteId, int $connectionIdentity): void;

    public function isActive(string $id, string $affiliateId, string $programId, string $siteId, string $code, CarbonImmutable $at): bool;
}
