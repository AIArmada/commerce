<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use Carbon\CarbonImmutable;

interface ProgramAttributionAuthority
{
    /** @return array{engineTouch: CarbonImmutable|null, provider: string, providerEventId: string} */
    public function verifyManagedEvent(string $siteId, string $externalReference, string $eventType, int $revenueMinor, ?string $currency, CarbonImmutable $occurredAt, ?string $clickId, ?string $redemptionReference): array;

    /** @return array{attribution_winner: string, attribution_decision_reason: string} */
    public function decide(?CarbonImmutable $engineTouch, CarbonImmutable $networkTouch, ?string $reportedWinner, ?string $reportedReason, bool $managed): array;
}
