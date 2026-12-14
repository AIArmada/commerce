<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Drivers\ExternalProgramAttributionAuthority;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionDecision;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final class AffiliateProgramAttributionAuthority implements ProgramAttributionAuthority
{
    public function __construct(private readonly ExternalProgramAttributionAuthority $external) {}

    /** @return array{engineTouch: CarbonImmutable|null, provider: string, providerEventId: string} */
    public function verifyManagedEvent(string $siteId, string $externalReference, string $eventType, int $revenueMinor, ?string $currency, CarbonImmutable $occurredAt, ?string $clickId, ?string $redemptionReference): array
    {
        if (! app()->bound(MerchantEventEvidenceVerifier::class)) {
            throw new InvalidArgumentException('Managed conversion requires independent source event verification.');
        }

        $evidence = app(MerchantEventEvidenceVerifier::class)->verify($siteId, $externalReference, $eventType);

        if ($evidence === null || $evidence->scopeReference !== $siteId
            || $evidence->externalReference !== $externalReference || $evidence->eventType !== $eventType
            || $evidence->revenueMinor !== $revenueMinor || $currency === null
            || mb_strtoupper($evidence->currency) !== $currency
            || ! $evidence->occurredAt->startOfSecond()->equalTo($occurredAt)
            || $evidence->networkClickId !== $clickId || $evidence->redemptionReference !== $redemptionReference
            || mb_trim($evidence->provider) === '' || mb_strlen($evidence->provider) > 120
            || mb_trim($evidence->providerEventId) === '' || mb_strlen($evidence->providerEventId) > 255
            || ($evidence->engineTouchAt !== null && $evidence->engineTouchAt->startOfSecond()->gt($occurredAt))) {
            throw new InvalidArgumentException('Managed conversion source evidence does not match the commercial event.');
        }

        return [
            'engineTouch' => $evidence->engineTouchAt,
            'provider' => $evidence->provider,
            'providerEventId' => $evidence->providerEventId,
        ];
    }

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
