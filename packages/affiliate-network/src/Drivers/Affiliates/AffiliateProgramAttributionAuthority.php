<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Drivers\ExternalProgramAttributionAuthority;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionDecision;
use Carbon\CarbonImmutable;
use LogicException;

final class AffiliateProgramAttributionAuthority implements ProgramAttributionAuthority
{
    public function __construct(private readonly ExternalProgramAttributionAuthority $external) {}

    public function decide(?CarbonImmutable $engineTouch, CarbonImmutable $networkTouch, ?string $reportedWinner, ?string $reportedReason, bool $managed): array
    {
        if (! $managed) {
            return $this->external->decide($engineTouch, $networkTouch, $reportedWinner, $reportedReason, false);
        }

        $decision = AttributionDecision::resolve($engineTouch, $networkTouch, true);

        return [
            'attribution_winner' => $decision->winner ?? throw new LogicException('Network touch did not resolve to an attribution decision.'),
            'attribution_decision_reason' => $decision->reason,
        ];
    }
}
