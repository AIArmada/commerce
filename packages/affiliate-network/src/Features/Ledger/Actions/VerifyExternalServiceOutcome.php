<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\ExternalServiceEvidenceVerifier;
use AIArmada\AffiliateNetwork\Data\ExternalServiceSubject;
use AIArmada\AffiliateNetwork\Data\VerifiedExternalServiceEvidence;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use InvalidArgumentException;

final class VerifyExternalServiceOutcome
{
    public function execute(ExternalServiceSubject $subject): VerifiedExternalServiceEvidence
    {
        $proof = app()->bound(ExternalServiceEvidenceVerifier::class)
            ? app(ExternalServiceEvidenceVerifier::class)->verify($subject)
            : null;

        if ($proof === null || ! $proof->matches($subject)) {
            throw new InvalidArgumentException('External paid service requires independent payment and eligibility evidence matching the commercial obligation.');
        }

        if (NetworkConversionLeg::query()->withoutGlobalScopes()->where('external_service_evidence_key', $proof->key())->exists()) {
            throw new InvalidArgumentException('External service evidence has already been allocated.');
        }

        return $proof;
    }

    public function correction(NetworkConversionLeg $root, string $operation, string $reference, int $previousRevenue, int $newRevenue, int $previousCommission, int $newCommission, ?string $evidenceReference): ?VerifiedExternalServiceEvidence
    {
        if ($root->managed_program_id !== null || ! ExternalServiceSubject::applies($root->event_type)) {
            return null;
        }

        return $this->execute(new ExternalServiceSubject(
            $operation,
            $root->site_id ?? throw new InvalidArgumentException('Service correction requires a merchant site.'),
            $root->offer_id,
            $root->affiliate_id,
            $root->external_reference,
            $root->event_type,
            $reference,
            $previousRevenue,
            $newRevenue,
            $root->revenue_currency ?? throw new InvalidArgumentException('Service correction requires revenue currency.'),
            $previousCommission,
            $newCommission,
            $root->commission_currency,
            $evidenceReference,
            $root->link_id,
            $root->coupon_code,
            $root->occurred_at,
            $root->external_service_evidence_key ?? throw new InvalidArgumentException('Service correction requires original independent evidence.'),
        ));
    }
}
