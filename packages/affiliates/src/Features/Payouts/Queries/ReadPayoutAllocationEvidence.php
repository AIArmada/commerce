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
use Illuminate\Support\Str;

final readonly class ReadPayoutAllocationEvidence implements PayoutAllocationEvidence
{
    private const array ACTIVE_ADJUSTMENT_STATUSES = ['pending', 'qualified', 'approved', 'paid'];

    /** @return array<string, mixed>|null */
    public function forConversion(string $conversionId, ?CarbonImmutable $asOf = null): ?array
    {
        if (! Str::isUuid($conversionId)) {
            return null;
        }

        $at = ($asOf ?? CarbonImmutable::now())->utc();
        $conversion = AffiliateConversion::query()
            ->forOwner()
            ->whereKey($conversionId)
            ->where(function ($query) use ($at): void {
                $query->whereNull('occurred_at')->orWhere('occurred_at', '<=', $at);
            })
            ->first();

        return $conversion === null ? null : $this->evidenceFor($conversion, $at);
    }

    /** @return list<array<string, mixed>> */
    public function forSourceReference(string $externalReference, ?CarbonImmutable $asOf = null, int $limit = 500): array
    {
        $at = ($asOf ?? CarbonImmutable::now())->utc();

        $conversions = array_values(AffiliateConversion::query()
            ->forOwner()
            ->where('external_reference', $externalReference)
            ->where(function ($query) use ($at): void {
                $query->whereNull('occurred_at')->orWhere('occurred_at', '<=', $at);
            })
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->limit(max(1, min(500, $limit)))
            ->get()
            ->all());

        return $this->evidenceForBatch($conversions, $at);
    }

    /**
     * @param  list<AffiliateConversion>  $conversions
     * @return list<array<string, mixed>>
     */
    private function evidenceForBatch(array $conversions, CarbonImmutable $asOf): array
    {
        if ($conversions === []) {
            return [];
        }

        $payoutIds = [];

        foreach ($conversions as $conversion) {
            $payoutIds[] = $conversion->affiliate_payout_id;

            foreach ($conversion->released_payout_ids ?? [] as $releasedId) {
                $payoutIds[] = $releasedId;
            }
        }

        $payoutIds = array_values(array_unique(array_filter($payoutIds, static fn (mixed $id): bool => is_string($id) && $id !== '')));
        $payoutsById = [];

        if ($payoutIds !== []) {
            foreach (AffiliatePayout::query()->withoutOwnerScope()->whereIn('id', $payoutIds)->get() as $payout) {
                $payoutsById[(string) $payout->getKey()] = $payout;
            }
        }

        $resolved = [];
        $usedPayouts = [];

        foreach ($conversions as $conversion) {
            [$payout, $linked] = $this->payoutForFromMap($conversion, $payoutsById, $asOf);
            $resolved[] = [$payout, $linked];

            if ($payout instanceof AffiliatePayout) {
                $usedPayouts[(string) $payout->getKey()] = $payout;
            }
        }

        $aggregateValidity = $this->allocationValidityByPayout(array_values($usedPayouts), $asOf);
        $parentIds = [];

        foreach ($conversions as $conversion) {
            if (! in_array($conversion->conversion_type, ['adjustment', 'reversal'], true)) {
                $parentIds[] = (string) $conversion->getKey();
            }
        }

        $childrenByParent = [];

        if ($parentIds !== []) {
            $children = AffiliateConversion::query()
                ->withoutOwnerScope()
                ->whereIn('parent_conversion_id', array_values(array_unique($parentIds)))
                ->where(function ($query) use ($asOf): void {
                    $query->whereNull('occurred_at')->orWhere('occurred_at', '<=', $asOf);
                })
                ->get([
                    'id',
                    'parent_conversion_id',
                    'conversion_type',
                    'status',
                    'commission_minor',
                    'commission_currency',
                    'owner_type',
                    'owner_id',
                    'payer_reference',
                    'rejected_at',
                    'reversed_at',
                ]);

            foreach ($children as $child) {
                $childrenByParent[(string) $child->parent_conversion_id][] = $child;
            }
        }

        $rows = [];

        foreach ($conversions as $index => $conversion) {
            [$payout, $linked] = $resolved[$index];
            $allocationValid = $payout instanceof AffiliatePayout
                && $this->conversionMatchesPayout($conversion, $payout, $asOf)
                && ($aggregateValidity[(string) $payout->getKey()] ?? false);
            [$adjustmentMinor, $reversalMinor] = $this->adjustmentTotalsFromChildren(
                $conversion,
                $childrenByParent[(string) $conversion->getKey()] ?? [],
                $asOf,
            );

            $rows[] = $this->formatEvidence(
                $conversion,
                $asOf,
                $payout,
                $linked,
                $allocationValid,
                $adjustmentMinor,
                $reversalMinor,
            );
        }

        return $rows;
    }

    /**
     * @param  array<string, AffiliatePayout>  $payoutsById
     * @return array{AffiliatePayout|null, bool}
     */
    private function payoutForFromMap(AffiliateConversion $conversion, array $payoutsById, CarbonImmutable $asOf): array
    {
        $current = $conversion->affiliate_payout_id;
        $released = $conversion->released_payout_ids ?? [];
        $ids = array_values(array_unique(array_filter([...$released, $current], static fn (?string $id): bool => $id !== null)));

        if ($ids === []) {
            return [null, false];
        }

        if (($conversion->owner_type === null) !== ($conversion->owner_id === null)) {
            return [null, true];
        }

        $payouts = [];

        foreach ($ids as $id) {
            $payout = $payoutsById[(string) $id] ?? null;

            if (! $payout instanceof AffiliatePayout
                || ! $this->sameOwner($conversion->owner_type, $conversion->owner_id, $payout->owner_type, $payout->owner_id)) {
                return [null, true];
            }

            $payouts[] = $payout;
        }

        $candidates = array_values(array_filter($payouts, function (AffiliatePayout $payout) use ($current, $asOf): bool {
            if ($payout->created_at === null || $payout->created_at->greaterThan($asOf)) {
                return false;
            }

            return (string) $payout->getKey() === $current || ! $this->payoutClosedByAsOf($payout, $asOf);
        }));

        if (count($candidates) > 1) {
            return [null, true];
        }

        $candidate = $candidates[0] ?? null;

        return [$candidate, $candidate !== null];
    }

    /**
     * @param  list<AffiliatePayout>  $payouts
     * @return array<string, bool>
     */
    private function allocationValidityByPayout(array $payouts, CarbonImmutable $asOf): array
    {
        if ($payouts === []) {
            return [];
        }

        $payoutIds = array_map(static fn (AffiliatePayout $payout): string => (string) $payout->getKey(), $payouts);
        $linkedByPayout = [];

        $linkedConversions = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where(function ($query) use ($payoutIds): void {
                $query->whereIn('affiliate_payout_id', $payoutIds);

                foreach ($payoutIds as $payoutId) {
                    $query->orWhereJsonContains('released_payout_ids', $payoutId);
                }
            })
            ->where(function ($query) use ($asOf): void {
                $query->whereNull('occurred_at')->orWhere('occurred_at', '<=', $asOf);
            })
            ->get([
                'id',
                'affiliate_payout_id',
                'released_payout_ids',
                'commission_minor',
                'commission_currency',
                'affiliate_id',
                'owner_type',
                'owner_id',
                'payer_reference',
            ]);

        foreach ($linkedConversions as $conversion) {
            $linkedIds = [];

            if ($conversion->affiliate_payout_id !== null) {
                $linkedIds[] = (string) $conversion->affiliate_payout_id;
            }

            foreach ($conversion->released_payout_ids ?? [] as $releasedId) {
                $linkedIds[] = $releasedId;
            }

            foreach (array_unique($linkedIds) as $payoutId) {
                if (! in_array($payoutId, $payoutIds, true)) {
                    continue;
                }

                $linkedByPayout[$payoutId][(string) $conversion->getKey()] = $conversion;
            }
        }

        $validity = [];

        foreach ($payouts as $payout) {
            $payoutId = (string) $payout->getKey();
            $linked = array_values($linkedByPayout[$payoutId] ?? []);
            $validity[$payoutId] = $this->allocationAggregateValid($payout, $linked, $asOf);
        }

        return $validity;
    }

    /** @param list<AffiliateConversion> $linked */
    private function allocationAggregateValid(AffiliatePayout $payout, array $linked, CarbonImmutable $asOf): bool
    {
        if ($payout->created_at === null || $payout->created_at->greaterThan($asOf)) {
            return false;
        }

        if (count($linked) !== (int) $payout->conversion_count || count($linked) < 1) {
            return false;
        }

        $total = 0;
        $affiliates = [];
        $payoutCurrency = mb_strtoupper(mb_trim((string) $payout->currency));

        foreach ($linked as $conversion) {
            $total += (int) $conversion->commission_minor;
            $affiliates[(string) $conversion->affiliate_id] = true;

            if (mb_strtoupper(mb_trim((string) $conversion->commission_currency)) !== $payoutCurrency
                || ! $this->sameNullableString($conversion->payer_reference, $payout->payer_reference)
                || ! $this->sameOwner($conversion->owner_type, $conversion->owner_id, $payout->owner_type, $payout->owner_id)) {
                return false;
            }
        }

        return $total === (int) $payout->total_minor && count($affiliates) === 1;
    }

    private function conversionMatchesPayout(AffiliateConversion $conversion, AffiliatePayout $payout, CarbonImmutable $asOf): bool
    {
        if ($payout->created_at === null || $payout->created_at->greaterThan($asOf)) {
            return false;
        }

        if (! $this->sameOwner($conversion->owner_type, $conversion->owner_id, $payout->owner_type, $payout->owner_id)) {
            return false;
        }

        $conversionCurrency = mb_strtoupper(mb_trim((string) $conversion->commission_currency));
        $payoutCurrency = mb_strtoupper(mb_trim((string) $payout->currency));

        if ($conversionCurrency === '' || $conversionCurrency !== $payoutCurrency) {
            return false;
        }

        if (! $this->sameNullableString($conversion->payer_reference, $payout->payer_reference)) {
            return false;
        }

        return app(AffiliateProfileReader::class)->matchesMorphType($payout->payee_type)
            && $payout->payee_id !== null
            && (string) $payout->payee_id === (string) $conversion->affiliate_id;
    }

    /**
     * @param  list<AffiliateConversion>  $children
     * @return array{int, int}
     */
    private function adjustmentTotalsFromChildren(AffiliateConversion $conversion, array $children, CarbonImmutable $asOf): array
    {
        if ($conversion->conversion_type === 'adjustment' || $conversion->conversion_type === 'reversal') {
            return [0, 0];
        }

        $parentCurrency = mb_strtoupper((string) $conversion->commission_currency);
        $adjustmentMinor = 0;
        $reversalMinor = 0;

        foreach ($children as $child) {
            if (mb_strtoupper((string) $child->commission_currency) !== $parentCurrency
                || ! $this->sameOwner($conversion->owner_type, $conversion->owner_id, $child->owner_type, $child->owner_id)
                || ! $this->sameNullableString($conversion->payer_reference, $child->payer_reference)) {
                continue;
            }

            $status = $child->status->getValue();

            if ($child->conversion_type === 'reversal') {
                if ($status === ReversedConversion::value()) {
                    $reversalMinor += (int) $child->commission_minor;
                }

                continue;
            }

            if ($child->conversion_type !== 'adjustment') {
                continue;
            }

            $qualifies = in_array($status, self::ACTIVE_ADJUSTMENT_STATUSES, true)
                || ($status === RejectedConversion::value() && $child->rejected_at !== null && $child->rejected_at->greaterThan($asOf))
                || ($status === ReversedConversion::value() && $child->reversed_at !== null && (
                    $child->reversed_at->greaterThan($asOf)
                    || ($conversion->status->equals(ReversedConversion::class)
                        && $conversion->reversed_at !== null
                        && $child->reversed_at->equalTo($conversion->reversed_at))
                ));

            if ($qualifies) {
                $adjustmentMinor += (int) $child->commission_minor;
            }
        }

        return [$adjustmentMinor, $reversalMinor];
    }

    /** @return array<string, mixed> */
    private function evidenceFor(AffiliateConversion $conversion, CarbonImmutable $asOf): array
    {
        [$payout, $linked] = $this->payoutFor($conversion, $asOf);
        $allocationValid = $payout instanceof AffiliatePayout && $this->allocationIsValid($conversion, $payout, $asOf);
        [$adjustmentMinor, $reversalMinor] = $this->adjustmentTotals($conversion, $asOf);

        return $this->formatEvidence($conversion, $asOf, $payout, $linked, $allocationValid, $adjustmentMinor, $reversalMinor);
    }

    /** @return array<string, mixed> */
    private function formatEvidence(AffiliateConversion $conversion, CarbonImmutable $asOf, ?AffiliatePayout $payout, bool $linked, bool $allocationValid, int $adjustmentMinor, int $reversalMinor): array
    {
        $payoutStatus = $payout instanceof AffiliatePayout ? $this->payoutStatusAsOf($payout, $asOf) : null;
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
                && ! $this->payoutClosedByAsOf($payout, $asOf);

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

        $commissionMinor = (int) $conversion->commission_minor;
        $netMinor = $commissionMinor + $adjustmentMinor + $reversalMinor;
        $reversedMinor = max(0, -($adjustmentMinor + $reversalMinor));
        $allocatedMinor = $allocationOpen ? $commissionMinor : 0;
        $verifiedPaidMinor = $verified ? $commissionMinor : 0;
        $verifiedPaidAt = $verified ? $payoutPaidAt : null;
        $rejectedAsOf = $conversion->status->equals(RejectedConversion::class)
            && ($conversion->rejected_at === null || $conversion->rejected_at->lessThanOrEqualTo($asOf));

        $state = match (true) {
            $rejectedAsOf => 'rejected',
            $conversion->conversion_type === 'reversal' && $conversion->status->equals(ReversedConversion::class)
                && ($conversion->reversed_at === null || $conversion->reversed_at->lessThanOrEqualTo($asOf)) => 'reversed',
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
            'payout_id' => $payout instanceof AffiliatePayout && $createdByAsOf ? (string) $payout->getKey() : null,
            'payout_reference' => $createdByAsOf ? $payout->reference : null,
            'payout_status' => $payoutStatus,
            'allocation_valid' => $allocationValid,
            'allocation_linked' => $linked,
            'allocated_at' => $allocationOpen ? $payoutCreatedAt->toIso8601String() : null,
            'verified_paid_at' => $verifiedPaidAt !== null ? $verifiedPaidAt->toIso8601String() : null,
            'settlement_confirmation_key' => $verifiedConfirmationKey,
            'occurred_at' => $conversion->occurred_at?->toIso8601String(),
            'as_of' => $asOf->toIso8601String(),
        ];
    }

    /** @return array{AffiliatePayout|null, bool} */
    private function payoutFor(AffiliateConversion $conversion, CarbonImmutable $asOf): array
    {
        $current = $conversion->affiliate_payout_id;
        $released = $conversion->released_payout_ids ?? [];
        $ids = array_values(array_unique(array_filter([...$released, $current], static fn (?string $id): bool => $id !== null)));

        if ($ids === []) {
            return [null, false];
        }

        if (($conversion->owner_type === null) !== ($conversion->owner_id === null)) {
            return [null, true];
        }

        $payouts = AffiliatePayout::query()
            ->withoutOwnerScope()
            ->whereIn('id', $ids)
            ->whereRaw('owner_type IS NOT DISTINCT FROM ?', [$conversion->owner_type])
            ->whereRaw('owner_id::text IS NOT DISTINCT FROM ?', [$conversion->owner_id === null ? null : (string) $conversion->owner_id])
            ->get();

        if ($payouts->count() !== count($ids)) {
            return [null, true];
        }

        $candidates = $payouts->filter(function (AffiliatePayout $payout) use ($current, $asOf): bool {
            if ($payout->created_at === null || $payout->created_at->greaterThan($asOf)) {
                return false;
            }

            return (string) $payout->getKey() === $current || ! $this->payoutClosedByAsOf($payout, $asOf);
        });

        if ($candidates->count() > 1) {
            return [null, true];
        }

        $candidate = $candidates->first();

        return [$candidate, $candidate !== null];
    }

    private function allocationIsValid(AffiliateConversion $conversion, AffiliatePayout $payout, CarbonImmutable $asOf): bool
    {
        if ($payout->created_at === null || $payout->created_at->greaterThan($asOf)) {
            return false;
        }

        if (! $this->sameOwner($conversion->owner_type, $conversion->owner_id, $payout->owner_type, $payout->owner_id)) {
            return false;
        }

        $conversionCurrency = mb_strtoupper(mb_trim((string) $conversion->commission_currency));
        $payoutCurrency = mb_strtoupper(mb_trim((string) $payout->currency));

        if ($conversionCurrency === '' || $conversionCurrency !== $payoutCurrency) {
            return false;
        }

        if (! $this->sameNullableString($conversion->payer_reference, $payout->payer_reference)) {
            return false;
        }

        if (! app(AffiliateProfileReader::class)->matchesMorphType($payout->payee_type)
            || $payout->payee_id === null
            || (string) $payout->payee_id !== (string) $conversion->affiliate_id) {
            return false;
        }

        $base = static fn () => AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where(static function ($query) use ($payout): void {
                $query->where('affiliate_payout_id', $payout->getKey())
                    ->orWhereJsonContains('released_payout_ids', (string) $payout->getKey());
            })
            ->where(static function ($query) use ($asOf): void {
                $query->whereNull('occurred_at')->orWhere('occurred_at', '<=', $asOf);
            });

        $aggregate = $base()
            ->selectRaw('COUNT(*) AS aggregate_count, COALESCE(SUM(commission_minor), 0) AS aggregate_total')
            ->selectRaw('COUNT(DISTINCT affiliate_id) AS affiliate_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN UPPER(commission_currency) IS DISTINCT FROM ? OR payer_reference IS DISTINCT FROM ? THEN 1 ELSE 0 END), 0) AS mismatch_count', [
                $payoutCurrency,
                $payout->payer_reference,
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
            ->where(function ($query) use ($payout): void {
                $query->whereRaw('owner_type IS DISTINCT FROM ?', [$payout->owner_type])
                    ->orWhereRaw('owner_id::text IS DISTINCT FROM ?', [$payout->owner_id === null ? null : (string) $payout->owner_id]);
            })
            ->exists();

        return ! $ownerMismatch;
    }

    private function payoutStatusAsOf(AffiliatePayout $payout, CarbonImmutable $asOf): ?string
    {
        $status = $payout->status->getValue();

        if ($payout->status->equals(CompletedPayout::class)) {
            return $payout->paid_at !== null && $payout->paid_at->lessThanOrEqualTo($asOf) ? $status : null;
        }

        if ($payout->status->equals(CancelledPayout::class)) {
            return $payout->cancelled_at !== null && $payout->cancelled_at->lessThanOrEqualTo($asOf) ? $status : null;
        }

        if ($payout->status->equals(FailedPayout::class)) {
            return $payout->failed_at !== null && $payout->failed_at->lessThanOrEqualTo($asOf) ? $status : null;
        }

        if ($payout->created_at === null || $payout->created_at->greaterThan($asOf)) {
            return null;
        }

        return $status;
    }

    private function payoutClosedByAsOf(AffiliatePayout $payout, CarbonImmutable $asOf): bool
    {
        if ($payout->status->equals(CancelledPayout::class)
            && ($payout->cancelled_at === null || $payout->cancelled_at->lessThanOrEqualTo($asOf))) {
            return true;
        }

        if ($payout->status->equals(FailedPayout::class)
            && ($payout->failed_at === null || $payout->failed_at->lessThanOrEqualTo($asOf))) {
            return true;
        }

        if ($payout->cancelled_at !== null && $payout->cancelled_at->lessThanOrEqualTo($asOf)) {
            return true;
        }

        return $payout->failed_at !== null && $payout->failed_at->lessThanOrEqualTo($asOf);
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
            ->where('affiliate_id', $conversion->affiliate_id)
            ->where(function ($query) use ($asOf, $conversion): void {
                $query->where(function ($adjustments) use ($asOf, $conversion): void {
                    $adjustments->where('conversion_type', 'adjustment')
                        ->where(function ($states) use ($asOf, $conversion): void {
                            $states->whereIn('status', self::ACTIVE_ADJUSTMENT_STATUSES)
                                ->orWhere(function ($rejectedAfter) use ($asOf): void {
                                    $rejectedAfter->where('status', RejectedConversion::value())
                                        ->whereNotNull('rejected_at')
                                        ->where('rejected_at', '>', $asOf);
                                })->orWhere(function ($reversedAfter) use ($asOf, $conversion): void {
                                    $reversedAfter->where('status', ReversedConversion::value())
                                        ->whereNotNull('reversed_at')
                                        ->where(function ($cutoff) use ($asOf, $conversion): void {
                                            $cutoff->where('reversed_at', '>', $asOf);

                                            if ($conversion->status->equals(ReversedConversion::class) && $conversion->reversed_at !== null) {
                                                $cutoff->orWhere('reversed_at', $conversion->reversed_at);
                                            }
                                        });
                                });
                        });
                })->orWhere(function ($reversals): void {
                    $reversals->where('conversion_type', 'reversal')
                        ->where('status', ReversedConversion::value());
                });
            })
            ->where(function ($query) use ($asOf): void {
                $query->whereNull('occurred_at')->orWhere('occurred_at', '<=', $asOf);
            })
            ->whereRaw('UPPER(commission_currency) = ?', [mb_strtoupper((string) $conversion->commission_currency)]);

        if ($conversion->owner_type === null || $conversion->owner_id === null) {
            $query->whereRaw('owner_type IS NOT DISTINCT FROM ?', [null])
                ->whereRaw('owner_id::text IS NOT DISTINCT FROM ?', [null]);
        } else {
            $query->whereRaw('owner_type IS NOT DISTINCT FROM ?', [$conversion->owner_type])
                ->whereRaw('owner_id::text IS NOT DISTINCT FROM ?', [(string) $conversion->owner_id]);
        }

        $query->whereRaw('payer_reference IS NOT DISTINCT FROM ?', [$conversion->payer_reference]);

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

    private function sameNullableString(mixed $left, mixed $right): bool
    {
        $left = $left === null ? null : (string) $left;
        $right = $right === null ? null : (string) $right;

        return $left === $right;
    }
}
