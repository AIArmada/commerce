<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedServiceAuthorization;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedServiceEligibilityReader;

final readonly class EvaluateVerifiedServiceEligibility implements VerifiedServiceAuthorization
{
    public function __construct(private VerifiedServiceEligibilityReader $reader) {}

    public function approvalReference(VerifiedMerchantEvent $event, string $route): ?string
    {
        if (! $event->requiresServiceAuthorization() || ! in_array($route, ['engine', 'network', 'incentive'], true)) {
            return null;
        }

        $approval = $this->reader->read($event, $route);

        if ($approval === null || $approval->identityKey !== $event->identityKey()
            || $approval->termsHash !== $event->identityTermsHash() || $approval->route !== $route
            || preg_match('/^[A-Z]{2}$/D', $approval->jurisdiction) !== 1
            || ! in_array($approval->industry, ['ordinary', 'medical', 'legal', 'other_regulated'], true)
            || ! in_array($approval->riskLevel, ['low', 'high'], true)
            || ! $approval->riskCleared || ! $approval->privacyApproved) {
            return null;
        }

        $references = [$approval->programApprovalReference, $approval->fundingReference, $approval->disclosureReference, $approval->riskReviewReference];

        if ($approval->riskLevel === 'high' || $approval->riskMakerReference !== null || $approval->riskCheckerReference !== null) {
            if ($approval->riskMakerReference === $approval->riskCheckerReference) {
                return null;
            }

            $references[] = $approval->riskMakerReference;
            $references[] = $approval->riskCheckerReference;
        }

        if ($approval->industry !== 'ordinary' || $approval->legalApprovalReference !== null) {
            $references[] = $approval->legalApprovalReference;
        }

        foreach ($references as $reference) {
            if ($reference === null || $reference === '' || $reference !== mb_trim($reference)
                || mb_strlen($reference) > 191 || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
                return null;
            }
        }

        return hash('sha256', json_encode([
            $approval->identityKey,
            $approval->termsHash,
            $route,
            $approval->jurisdiction,
            $approval->industry,
            $approval->riskLevel,
            $references,
        ], JSON_THROW_ON_ERROR));
    }
}
