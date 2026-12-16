<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Queries;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAllocationEvidence;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\CancelledPayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use Carbon\CarbonImmutable;

final readonly class ReadPayoutAllocationEvidence implements PayoutAllocationEvidence
{
    /** @return array<string, mixed>|null */
    public function forConversion(string $conversionId): ?array
    {
        $conversion = AffiliateConversion::query()->whereKey($conversionId)->first();

        return $conversion === null ? null : $this->evidenceFor($conversion);
    }

    /** @return list<array<string, mixed>> */
    public function forSourceReference(string $externalReference): array
    {
        return array_values(AffiliateConversion::query()
            ->where('external_reference', $externalReference)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->map(fn (AffiliateConversion $conversion): array => $this->evidenceFor($conversion))
            ->all());
    }

    /** @return array<string, mixed> */
    private function evidenceFor(AffiliateConversion $conversion): array
    {
        $payout = $conversion->affiliate_payout_id !== null
            ? AffiliatePayout::query()->whereKey($conversion->affiliate_payout_id)->first()
            : null;

        if ($payout !== null
            && ($payout->owner_type !== $conversion->owner_type || (string) $payout->owner_id !== (string) $conversion->owner_id)) {
            $payout = null;
        }

        $adjustments = AffiliateConversion::query()
            ->where('parent_conversion_id', $conversion->getKey())
            ->where('conversion_type', 'adjustment')
            ->get();

        $reversedMinor = 0;

        foreach ($adjustments as $adjustment) {
            $reversedMinor += max(0, -((int) $adjustment->commission_minor));
        }

        $commissionMinor = (int) $conversion->commission_minor;
        $allocatedMinor = $payout !== null
            && ! $payout->status->equals(CancelledPayout::class)
            && ! $payout->status->equals(FailedPayout::class)
            ? $commissionMinor
            : 0;
        $verified = $payout !== null
            && $payout->status->equals(CompletedPayout::class)
            && $payout->settlement_confirmation_key !== null
            && $payout->paid_at !== null;
        $verifiedPaidMinor = $verified ? $commissionMinor : 0;
        $verifiedPaidAt = $verified ? $payout->paid_at : null;

        $state = match (true) {
            $reversedMinor >= $commissionMinor && $commissionMinor > 0 => 'reversed',
            $reversedMinor > 0 => 'partially_reversed',
            $verified => 'verified_paid',
            $allocatedMinor > 0 => 'allocated',
            default => 'unallocated',
        };

        return [
            'conversion_id' => (string) $conversion->getKey(),
            'source_reference' => $conversion->external_reference,
            'affiliate_id' => (string) $conversion->affiliate_id,
            'program_id' => $conversion->affiliate_program_id,
            'owner_type' => $conversion->owner_type,
            'owner_id' => $conversion->owner_id !== null ? (string) $conversion->owner_id : null,
            'currency' => (string) $conversion->commission_currency,
            'commission_minor' => $commissionMinor,
            'allocated_minor' => $allocatedMinor,
            'verified_paid_minor' => $verifiedPaidMinor,
            'reversed_minor' => $reversedMinor,
            'net_minor' => $commissionMinor - $reversedMinor,
            'state' => $state,
            'payout_id' => $payout !== null ? (string) $payout->getKey() : null,
            'payout_reference' => $payout?->reference,
            'payout_status' => $payout?->status?->getValue(),
            'allocated_at' => $payout?->created_at?->toIso8601String(),
            'verified_paid_at' => $verifiedPaidAt?->toIso8601String(),
            'settlement_confirmation_key' => $verified ? $payout->settlement_confirmation_key : null,
            'occurred_at' => $conversion->occurred_at?->toIso8601String(),
            'as_of' => CarbonImmutable::now()->toIso8601String(),
        ];
    }
}
