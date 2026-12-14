<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use Carbon\CarbonImmutable;

interface ManagedProgramCommission
{
    public function assertProgram(string $programId, SiteRecord $site, int $connectionIdentity): void;

    public function resolve(OfferRecord $offer, SiteRecord $site, string $affiliateId, int $revenueMinor, string $currency, string $eventType, CarbonImmutable $occurredAt, bool $commit, int $connectionIdentity): int;
}
