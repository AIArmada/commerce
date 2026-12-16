<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Queries;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAllocationEvidence;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\CancelledPayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use Carbon\CarbonImmutable;

final readonly class ReadPayoutAllocationEvidence implements PayoutAllocationEvidence
{
    private const array ACTIVE_ADJUSTMENT_STATUSES = ['pending', 'qualified', 'approved', 'paid'];

    /** @return array<string, mixed>|null */
    public function forConversion(string $conversionId, ?CarbonImmutable $asOf = null): ?array
    {
        $at = ($asOf ?? CarbonImmutable::now())->utc();
        $conversion = AffiliateConversion::query()->forOwner()->whereKey($conversionId)->first();

        return $conversion === null ? null : $this->evidenceFor($conversion, $at);
    }

    /** @return list<array<string, mixed>> */
    public function forSourceReference(string $externalReference, ?CarbonImmutable $asOf = null): array
    {
        $at = ($asOf ?? CarbonImmutable::now())->utc();

        return array_values(AffiliateConversion::query()
            ->forOwner()
            ->where('external_reference', $externalReference)
            ->where(function ($query) use ($at): void {
                $query->whereNull('occurred_at')->orWhere('occurred_at', '<=', $at);
            })
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->map(fn (AffiliateConversion $conversion): array => $this->evidenceFor($conversion, $at))
            ->all());
    }

    /** @return array<string, mixed> */
    private function evidenceFor(AffiliateConversion $conversion, CarbonImmutable $asOf): array
    {
        $payout = $conversion->affiliate_payout_id !== null
            ? $this->payoutFor($conversion)
            : null;
        $allocationValid = $payout instanceof AffiliatePayout && $this->allocationIsValid($conversion, $payout);
        $payoutStatus = $payout?->status?->getValue();
        $payoutCreatedAt = $payout?->created_at;
        $payoutPaidAt = $payout?->paid_at;
        $createdByAsOf = $payoutCreatedAt !== null && $payoutCreatedAt->lessThanOrEqualTo($asOf);
        $paidByAsOf = $payoutPaidAt !== null && $payoutPaidAt->lessThanOrEqualTo($asOf);
        $allocationOpen = false;
        $verified = false;
        $verifiedConfirmationKey = null;

        if ($payout instanceof AffiliatePayout) {
            $allocationOpen = $allocationValid
                && $createdByAsOf
                && ! $payout->status->equals(CancelledPayout::class)
                && ! $payout->status->equals(FailedPayout::class);

            $settledConversion = $allocationValid
                && ($conversion->status->equals(PaidConversion::class) || $conversion->status->equals(ReversedConversion::class))
                && $conversion->paid_at !== null
                && $conversion->paid_at->lessThanOrEqualTo($asOf);

            $verified = $allocationOpen
                && $settledConversion
                && $payout->status->equals(CompletedPayout::class)
                && is_string($payout->settlement_confirmation_key)
                && $payout->settlement_confirmation_key !== ''
                && is_array($payout->settlement_evidence)
                && $payout->settlement_evidence !== []
                && $paidByAsOf;

            if ($verified) {
                $verifiedConfirmationKey = $payout->settlement_confirmation_key;
            }
        }

        [$adjustmentMinor, $reversalMinor] = $this->adjustmentTotals($conversion, $asOf);
        $commissionMinor = (int) $conversion->commission_minor;
        $netMinor = $commissionMinor + $adjustmentMinor + $reversalMinor;
        $reversedMinor = max(0, -($adjustmentMinor + $reversalMinor));
        $allocatedMinor = $allocationOpen ? $commissionMinor : 0;
        $verifiedPaidMinor = $verified ? $commissionMinor : 0;
        $verifiedPaidAt = $verified ? $payoutPaidAt : null;

        $state = match (true) {
            $conversion->status->equals(RejectedConversion::class) => 'rejected',
            $conversion->conversion_type === 'adjustment' && $verified && $commissionMinor < 0 => 'verified_adjustment',
            $commissionMinor > 0 && $netMinor <= 0 => 'reversed',
            $reversedMinor > 0 => 'partially_reversed',
            $verified => 'verified_paid',
            $allocatedMinor !== 0 => 'allocated',
            default => 'unallocated',
        };

        return [
            'conversion_id' => (string) $conversion->getKey(),
            'conversion_type' => $conversion->conversion_type,
            'event_type' => $conversion->event_type,
            'origin' => $conversion->origin,
            'source_reference' => $conversion->external_reference,
            'accepted_external_leg_id' => $conversion->accepted_external_leg_id,
            'source_ref' => $conversion->source_ref,
            'source_scope' => $conversion->source_scope,
            'affiliate_id' => (string) $conversion->affiliate_id,
            'program_id' => $conversion->affiliate_program_id,
            'payer_reference' => $conversion->payer_reference,
            'owner_type' => $conversion->owner_type,
            'owner_id' => $conversion->owner_id === null ? null : (string) $conversion->owner_id,
            'currency' => mb_strtoupper((string) $conversion->commission_currency),
            'commission_minor' => $commissionMinor,
            'adjustment_minor' => $adjustmentMinor,
            'reversal_minor' => $reversalMinor,
            'allocated_minor' => $allocatedMinor,
            'verified_paid_minor' => $verifiedPaidMinor,
            'reversed_minor' => $reversedMinor,
            'net_minor' => $netMinor,
            'state' => $state,
            'payout_id' => $payout instanceof AffiliatePayout ? (string) $payout->getKey() : null,
            'payout_reference' => $payout?->reference,
            'payout_status' => $payoutStatus,
            'allocation_valid' => $allocationValid,
            'allocated_at' => $allocationOpen ? $payoutCreatedAt->toIso8601String() : null,
            'verified_paid_at' => $verifiedPaidAt !== null ? $verifiedPaidAt->toIso8601String() : null,
            'settlement_confirmation_key' => $verifiedConfirmationKey,
            'occurred_at' => $conversion->occurred_at?->toIso8601String(),
            'as_of' => $asOf->toIso8601String(),
        ];
    }

    private function payoutFor(AffiliateConversion $conversion): ?AffiliatePayout
    {
        if ($conversion->affiliate_payout_id === null) {
            return null;
        }

        $query = AffiliatePayout::query()
            ->withoutOwnerScope()
            ->whereKey($conversion->affiliate_payout_id);

        if ($conversion->owner_type === null || $conversion->owner_id === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $query->where('owner_type', $conversion->owner_type)->where('owner_id', (string) $conversion->owner_id);
        }

        return $query->first();
    }

    private function allocationIsValid(AffiliateConversion $conversion, AffiliatePayout $payout): bool
    {
        if (! $this->sameOwner($conversion->owner_type, $conversion->owner_id, $payout->owner_type, $payout->owner_id)) {
            return false;
        }

        if (mb_strtoupper((string) $conversion->commission_currency) !== mb_strtoupper((string) $payout->currency)) {
            return false;
        }

        if ((string) $conversion->payer_reference !== (string) $payout->payer_reference) {
            return false;
        }

        if (! app(AffiliateProfileReader::class)->matchesMorphType($payout->payee_type)
            || $payout->payee_id === null
            || (string) $payout->payee_id !== (string) $conversion->affiliate_id) {
            return false;
        }

        $base = static fn () => AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('affiliate_payout_id', $payout->getKey());

        $aggregate = $base()
            ->selectRaw('COUNT(*) AS aggregate_count, COALESCE(SUM(commission_minor), 0) AS aggregate_total')
            ->selectRaw('COUNT(DISTINCT affiliate_id) AS affiliate_count')
            ->selectRaw('SUM(CASE WHEN UPPER(commission_currency) <> ? OR payer_reference <> ? THEN 1 ELSE 0 END) AS mismatch_count', [
                mb_strtoupper((string) $payout->currency),
                (string) $payout->payer_reference,
            ])
            ->toBase()
            ->first();

        if ($aggregate === null
            || (int) $aggregate->aggregate_count !== (int) $payout->conversion_count
            || (int) $aggregate->aggregate_count < 1
            || (int) $aggregate->aggregate_total !== (int) $payout->total_minor
            || (int) $aggregate->affiliate_count !== 1
            || (int) $aggregate->mismatch_count !== 0) {
            return false;
        }

        $ownerMismatch = $base()
            ->when(
                $payout->owner_type === null || $payout->owner_id === null,
                fn ($inner) => $inner->where(static fn ($q) => $q->whereNotNull('owner_type')->orWhereNotNull('owner_id')),
                fn ($inner) => $inner->where(static fn ($q) => $q->where('owner_type', '<>', $payout->owner_type)->orWhere('owner_id', '<>', (string) $payout->owner_id)),
            )
            ->exists();

        return ! $ownerMismatch;
    }

    /** @return array{int, int} */
    private function adjustmentTotals(AffiliateConversion $conversion, CarbonImmutable $asOf): array
    {
        if ($conversion->conversion_type === 'adjustment' || $conversion->conversion_type === 'reversal') {
            return [0, 0];
        }

        $query = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('parent_conversion_id', $conversion->getKey())
            ->where(function ($query): void {
                $query->where(function ($adjustments): void {
                    $adjustments->where('conversion_type', 'adjustment')
                        ->whereIn('status', self::ACTIVE_ADJUSTMENT_STATUSES);
                })->orWhere(function ($reversals): void {
                    $reversals->where('conversion_type', 'reversal')
                        ->where('status', ReversedConversion::value());
                });
            })
            ->where(function ($query) use ($asOf): void {
                $query->whereNull('occurred_at')->orWhere('occurred_at', '<=', $asOf);
            })
            ->whereRaw('UPPER(commission_currency) = ?', [mb_strtoupper((string) $conversion->commission_currency)])
            ->where('payer_reference', (string) $conversion->payer_reference);

        if ($conversion->owner_type === null || $conversion->owner_id === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $query->where('owner_type', $conversion->owner_type)->where('owner_id', (string) $conversion->owner_id);
        }

        $adjustmentMinor = 0;
        $reversalMinor = 0;

        foreach ($query->get(['conversion_type', 'commission_minor']) as $child) {
            if ($child->conversion_type === 'reversal') {
                $reversalMinor += (int) $child->commission_minor;
            } else {
                $adjustmentMinor += (int) $child->commission_minor;
            }
        }

        return [$adjustmentMinor, $reversalMinor];
    }

    private function sameOwner(?string $leftType, string | int | null $leftId, ?string $rightType, string | int | null $rightId): bool
    {
        if ($leftType !== $rightType) {
            return false;
        }

        return ($leftId === null ? null : (string) $leftId) === ($rightId === null ? null : (string) $rightId);
    }
}
