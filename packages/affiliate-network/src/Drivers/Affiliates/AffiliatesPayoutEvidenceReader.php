<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\CreatorPayoutEvidenceReader;
use AIArmada\AffiliateNetwork\Data\CreatorPayoutEvidence;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class AffiliatesPayoutEvidenceReader implements CreatorPayoutEvidenceReader
{
    public function __construct(private object | string $source) {}

    /** @return list<CreatorPayoutEvidence>|null */
    public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency, ?string $sourceReference = null, ?string $managedProgramId = null): ?array
    {
        if (! is_callable([$this->source, 'forSourceReference'])) {
            throw new InvalidArgumentException('Payout allocation evidence reader requires forSourceReference.');
        }

        $rows = call_user_func([$this->source, 'forSourceReference'], $externalReference);

        if (! is_array($rows)) {
            return null;
        }

        $matches = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                return null;
            }

            if (! isset($row['accepted_external_leg_id'], $row['source_ref'])) {
                return null;
            }

            if ($row['accepted_external_leg_id'] !== $legId) {
                continue;
            }

            if ($sourceReference !== null && $row['source_ref'] !== $sourceReference) {
                continue;
            }

            if (($row['source_reference'] ?? null) !== $externalReference
                || ($row['affiliate_id'] ?? null) !== $affiliateId
                || mb_strtoupper((string) ($row['currency'] ?? '')) !== mb_strtoupper($currency)
                || ($managedProgramId !== null && ($row['program_id'] ?? null) !== $managedProgramId)
                || ($row['state'] ?? null) !== 'verified_paid') {
                continue;
            }

            $verified = $row['verified_paid_minor'] ?? null;
            $paidAt = $row['verified_paid_at'] ?? null;
            $confirmation = $row['settlement_confirmation_key'] ?? null;

            if (! is_int($verified) || $verified <= 0 || ! is_string($paidAt) || $paidAt === ''
                || ! is_string($confirmation) || $confirmation === ''
                || ($row['payout_status'] ?? null) !== 'completed') {
                continue;
            }

            $conversionId = (string) ($row['conversion_id'] ?? '');
            $payoutId = (string) ($row['payout_id'] ?? '');

            if ($conversionId === '' || $payoutId === '') {
                return null;
            }

            $matches[$conversionId . '|' . $payoutId . '|' . $confirmation] = new CreatorPayoutEvidence(
                $legId,
                $externalReference,
                $verified,
                mb_strtoupper($currency),
                CarbonImmutable::parse($paidAt),
                $confirmation,
            );
        }

        if (count($matches) > 1) {
            return null;
        }

        return array_values($matches);
    }
}
