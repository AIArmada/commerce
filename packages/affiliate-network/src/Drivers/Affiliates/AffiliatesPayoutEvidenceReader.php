<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\CreatorPayoutEvidenceReader;
use AIArmada\AffiliateNetwork\Data\CreatorPayoutEvidence;
use Carbon\CarbonImmutable;

final readonly class AffiliatesPayoutEvidenceReader implements CreatorPayoutEvidenceReader
{
    public function __construct(private object | string $source) {}

    public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency): array
    {
        if (! is_callable([$this->source, 'forSourceReference'])) {
            return [];
        }

        $rows = call_user_func([$this->source, 'forSourceReference'], $externalReference);

        if (! is_array($rows)) {
            return [];
        }

        $evidence = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ($row['affiliate_id'] ?? null) !== $affiliateId
                || mb_strtoupper((string) ($row['currency'] ?? '')) !== mb_strtoupper($currency)
                || ($row['source_reference'] ?? null) !== $externalReference) {
                continue;
            }

            $verified = $row['verified_paid_minor'] ?? 0;
            $paidAt = $row['verified_paid_at'] ?? null;

            if (! is_int($verified) || $verified <= 0 || ! is_string($paidAt) || $paidAt === '') {
                continue;
            }

            $reference = $row['settlement_confirmation_key'] ?? $row['payout_reference'] ?? $row['payout_id'] ?? $externalReference;

            if (! is_string($reference) || $reference === '') {
                continue;
            }

            $evidence[] = new CreatorPayoutEvidence($legId, $externalReference, $verified, mb_strtoupper($currency), CarbonImmutable::parse($paidAt), $reference);
        }

        return $evidence;
    }
}
