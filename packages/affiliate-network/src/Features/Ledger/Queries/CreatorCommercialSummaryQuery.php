<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Contracts\CreatorPayoutEvidenceReader;
use AIArmada\AffiliateNetwork\Data\CreatorCommercialSummary;
use AIArmada\AffiliateNetwork\Data\CreatorEarningsBreakdown;
use AIArmada\AffiliateNetwork\Data\CreatorEarningsStatement;
use AIArmada\AffiliateNetwork\Data\CreatorObligationReconciliation;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\CreatorPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Platform\LedgerSourceRef;
use Carbon\CarbonImmutable;
use RuntimeException;

final readonly class CreatorCommercialSummaryQuery
{
    public function __construct(
        private ?CreatorPayoutEvidenceReader $payoutEvidence = null,
    ) {}

    /** @return array<string, CreatorCommercialSummary> */
    public function for(string $affiliateId): array
    {
        $legs = NetworkConversionLeg::query()->where('affiliate_id', $affiliateId);
        $rows = (clone $legs)
            ->selectRaw('UPPER(commission_currency) AS currency')
            ->selectRaw('SUM(CASE WHEN status = ? THEN payout_minor ELSE 0 END) AS pending_minor', [LegStatus::Pending->value])
            ->selectRaw('SUM(CASE WHEN status = ? AND fulfilled_at IS NULL THEN payout_minor ELSE 0 END) AS unfulfilled_minor', [LegStatus::Posted->value])
            ->selectRaw('SUM(CASE WHEN status = ? AND fulfilled_at IS NOT NULL THEN payout_minor ELSE 0 END) AS recorded_fulfillment_minor', [LegStatus::Posted->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN payout_minor ELSE 0 END) AS reversed_minor', [LegStatus::Reversed->value])
            ->groupByRaw('UPPER(commission_currency)')
            ->toBase()
            ->get();

        $reversals = (clone $legs)
            ->where('status', LegStatus::Reversed->value)
            ->whereNotNull('metadata->reverses_id')
            ->whereIn('parent_leg_id', (clone $legs)->whereNull('parent_leg_id')->whereNotNull('fulfilled_at')->select('id'))
            ->selectRaw('UPPER(commission_currency) AS currency, SUM(payout_minor) AS reversal_minor')
            ->groupByRaw('UPPER(commission_currency)')
            ->toBase()
            ->pluck('reversal_minor', 'currency');

        $paid = CreatorPayment::query()->withoutOwnerScope()
            ->where('affiliate_id', $affiliateId)
            ->whereIn('leg_id', (clone $legs)->whereNull('parent_leg_id')->where('payout_operator', PayoutOperator::HostManual->value)->select('id'))
            ->selectRaw('UPPER(currency) AS currency, SUM(amount_minor) AS paid_minor')
            ->groupByRaw('UPPER(currency)')->toBase()->pluck('paid_minor', 'currency');

        $obligations = $this->obligations($affiliateId);
        $outstanding = [];
        $partial = [];
        $unmatched = [];
        $verifiedPaid = [];
        $partialPaid = [];
        $unknown = [];

        foreach ($obligations as $obligation) {
            $currency = $obligation->currency;
            $outstanding[$currency] = ($outstanding[$currency] ?? 0) + $obligation->outstandingMinor;
            $verifiedPaid[$currency] = ($verifiedPaid[$currency] ?? 0) + $obligation->verifiedPaidMinor;
            $partialPaid[$currency] = ($partialPaid[$currency] ?? 0) + ($obligation->partialPaid ? $obligation->verifiedPaidMinor : 0);
            $unknown[$currency] = ($unknown[$currency] ?? false) || $obligation->paidEvidenceUnknown;
        }

        $rootIds = NetworkConversionLeg::query()->where('affiliate_id', $affiliateId)->whereNull('parent_leg_id')->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all();
        $rootCurrencies = NetworkConversionLeg::query()->where('affiliate_id', $affiliateId)->whereNull('parent_leg_id')->pluck('commission_currency', 'id');
        $duplicateCounts = [];
        $seenReferences = [];

        foreach (CreatorPayment::query()->withoutOwnerScope()->where('affiliate_id', $affiliateId)->get() as $payment) {
            $legId = (string) $payment->leg_id;
            $paymentCurrency = mb_strtoupper((string) $payment->currency);

            if (! in_array($legId, $rootIds, true) || mb_strtoupper((string) ($rootCurrencies[$legId] ?? '')) !== $paymentCurrency) {
                $unmatched[$paymentCurrency] = ($unmatched[$paymentCurrency] ?? 0) + (int) $payment->amount_minor;

                continue;
            }

            $refKey = $legId . '|' . (string) $payment->reference;
            $seenReferences[$refKey] = ($seenReferences[$refKey] ?? 0) + 1;

            if ($seenReferences[$refKey] === 2) {
                $duplicateCounts[$paymentCurrency] = ($duplicateCounts[$paymentCurrency] ?? 0) + 1;
            }
        }

        $summaries = [];

        foreach ($rows as $row) {
            $currency = mb_strtoupper((string) $row->currency);
            $summaries[$currency] = new CreatorCommercialSummary(
                currency: $currency,
                pendingMinor: (int) $row->pending_minor,
                unfulfilledMinor: (int) $row->unfulfilled_minor,
                recordedFulfillmentMinor: (int) $row->recorded_fulfillment_minor,
                reversedMinor: (int) $row->reversed_minor,
                postFulfillmentReversalMinor: (int) ($reversals[$currency] ?? 0),
                verifiedHostPaidMinor: (int) ($paid[$currency] ?? 0),
                payableMinor: (int) $row->unfulfilled_minor,
                ledgerFulfilledMinor: (int) $row->recorded_fulfillment_minor,
                verifiedPaidMinor: (int) ($verifiedPaid[$currency] ?? 0),
                outstandingMinor: (int) ($outstanding[$currency] ?? 0),
                partialPaidMinor: (int) ($partialPaid[$currency] ?? 0),
                unmatchedPaymentMinor: (int) ($unmatched[$currency] ?? 0),
                duplicatePaymentCount: (int) ($duplicateCounts[$currency] ?? 0),
                paidEvidenceUnknown: (bool) ($unknown[$currency] ?? false),
            );
        }

        return $summaries;
    }

    /**
     * @return list<CreatorObligationReconciliation>
     */
    public function obligations(string $affiliateId, ?string $currency = null): array
    {
        $query = NetworkConversionLeg::query()
            ->where('affiliate_id', $affiliateId)
            ->whereNull('parent_leg_id')
            ->orderBy('occurred_at')
            ->orderBy('id');

        if ($currency !== null && $currency !== '') {
            $query->where('commission_currency', mb_strtoupper($currency));
        }

        $roots = $query->get();
        $rootIds = $roots->map(static fn (NetworkConversionLeg $leg): string => (string) $leg->getKey())->all();
        $adjustments = $rootIds === [] ? collect() : NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->whereIn('parent_leg_id', $rootIds)
            ->where('status', LegStatus::Posted->value)
            ->whereNotNull('adjustment_sequence')
            ->get()
            ->groupBy('parent_leg_id');
        $manualPayments = $rootIds === [] ? collect() : CreatorPayment::query()
            ->withoutOwnerScope()
            ->where('affiliate_id', $affiliateId)
            ->whereIn('leg_id', $rootIds)
            ->get()
            ->groupBy('leg_id');
        $result = [];

        foreach ($roots as $root) {
            $currencyCode = mb_strtoupper((string) $root->commission_currency);
            $rootKey = (string) $root->getKey();
            $net = (int) $root->payout_minor;

            foreach ($adjustments->get($rootKey, collect()) as $adjustment) {
                if (mb_strtoupper((string) $adjustment->commission_currency) === $currencyCode) {
                    $net += (int) $adjustment->payout_minor;
                }
            }

            $isAffiliateLedger = $root->payout_operator === PayoutOperator::AffiliateLedger;
            $paidUnknown = false;
            $paid = 0;
            $references = [];

            if ($isAffiliateLedger) {
                $sourceReference = LedgerSourceRef::forLeg($root->link_id, $root->coupon_code, (string) $root->offer_id, $root->site_id);
                $readerEvidence = $this->payoutEvidence?->payoutsForObligation($affiliateId, $rootKey, (string) $root->external_reference, $currencyCode, $sourceReference, $root->managed_program_id);

                if ($readerEvidence === null) {
                    $paidUnknown = true;
                }

                foreach ($readerEvidence ?? [] as $evidence) {
                    if ($evidence->currency === $currencyCode && $evidence->legId === $rootKey) {
                        $paid += $evidence->amountMinor;
                        $references[] = $evidence->reference;
                    }
                }
            } else {
                foreach ($manualPayments->get($rootKey, collect()) as $payment) {
                    if (mb_strtoupper((string) $payment->currency) === $currencyCode) {
                        $paid += (int) $payment->amount_minor;
                        $references[] = (string) $payment->reference;
                    }
                }
            }

            $tracked = in_array($root->status, [LegStatus::Pending, LegStatus::Posted, LegStatus::Reversed], true);
            $net = $tracked ? max(0, $net) : 0;
            $openStatus = in_array($root->status, [LegStatus::Pending, LegStatus::Posted], true);
            $allocatedPaid = $net === 0 ? 0 : min($paid, $net);
            $outstanding = $openStatus ? max(0, $net - $allocatedPaid) : 0;
            $bucket = match (true) {
                $root->status === LegStatus::Pending => 'pending',
                $root->status === LegStatus::Posted && $root->fulfilled_at === null => 'payable',
                $root->status === LegStatus::Posted => 'ledger_fulfilled',
                $root->status === LegStatus::Reversed => 'reversed',
                $root->status === LegStatus::Superseded => 'superseded',
                default => 'provisional',
            };

            $result[] = new CreatorObligationReconciliation(
                legId: $rootKey,
                siteId: (string) $root->site_id,
                offerId: (string) $root->offer_id,
                affiliateId: (string) $root->affiliate_id,
                currency: $currencyCode,
                payoutOperator: $root->payout_operator,
                statusBucket: $bucket,
                commissionMinor: (int) $root->commission_minor,
                netPayoutMinor: $net,
                verifiedPaidMinor: $allocatedPaid,
                outstandingMinor: $outstanding,
                partialPaid: $openStatus && $allocatedPaid > 0 && $allocatedPaid < $net,
                occurredAt: $root->occurred_at,
                fulfilledAt: $root->fulfilled_at,
                agreementId: $root->agreement_id,
                agreementVersion: $root->agreement_version,
                paymentReferences: $references,
                paidEvidenceUnknown: $paidUnknown,
            );
        }

        return $result;
    }

    /**
     * @return list<CreatorEarningsBreakdown>
     */
    public function breakdown(string $affiliateId, ?string $currency = null): array
    {
        $grouped = [];
        $obligations = $this->obligations($affiliateId, $currency);

        foreach ($obligations as $obligation) {
            $key = $obligation->siteId . '|' . $obligation->offerId . '|' . $obligation->payoutOperator->value . '|' . $obligation->currency;
            $grouped[$key] ??= ['count' => 0, 'net' => 0, 'paid' => 0, 'outstanding' => 0];
            $grouped[$key]['count']++;
            $grouped[$key]['net'] += $obligation->netPayoutMinor;
            $grouped[$key]['paid'] += $obligation->verifiedPaidMinor;
            $grouped[$key]['outstanding'] += $obligation->outstandingMinor;
        }

        $result = [];

        foreach ($obligations as $obligation) {
            $key = $obligation->siteId . '|' . $obligation->offerId . '|' . $obligation->payoutOperator->value . '|' . $obligation->currency;

            if (isset($result[$key])) {
                continue;
            }

            $result[$key] = new CreatorEarningsBreakdown(
                siteId: $obligation->siteId,
                offerId: $obligation->offerId,
                payoutOperator: $obligation->payoutOperator,
                currency: $obligation->currency,
                obligations: $grouped[$key]['count'],
                netPayoutMinor: $grouped[$key]['net'],
                verifiedPaidMinor: $grouped[$key]['paid'],
                outstandingMinor: $grouped[$key]['outstanding'],
            );
        }

        return array_values($result);
    }

    public function statementForPeriod(string $affiliateId, string $currency, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): CreatorEarningsStatement
    {
        $currency = mb_strtoupper($currency);
        $legs = NetworkConversionLeg::query()
            ->where('affiliate_id', $affiliateId)
            ->get()
            ->filter(static fn (NetworkConversionLeg $leg): bool => mb_strtoupper((string) $leg->commission_currency) === $currency);
        $roots = $legs->filter(static fn (NetworkConversionLeg $leg): bool => $leg->parent_leg_id === null)->keyBy(static fn (NetworkConversionLeg $leg): string => (string) $leg->getKey());
        $children = $legs->filter(static fn (NetworkConversionLeg $leg): bool => $leg->parent_leg_id !== null)->groupBy('parent_leg_id');
        $payments = CreatorPayment::query()->withoutOwnerScope()
            ->where('affiliate_id', $affiliateId)->where('currency', $currency)->get()->groupBy('leg_id');
        $rootIds = $roots->keys()->map(static fn (mixed $id): string => (string) $id)->all();

        $asOfOutstanding = function (CarbonImmutable $cutoff, bool $inclusive) use ($roots, $children, $payments, $affiliateId, $currency): int {
            $total = 0;

            foreach ($roots as $root) {
                if ($inclusive ? $root->occurred_at->gt($cutoff) : $root->occurred_at->gte($cutoff)) {
                    continue;
                }

                $net = (int) $root->payout_minor;

                foreach ($children->get((string) $root->getKey(), collect()) as $child) {
                    if ($child->adjustment_sequence === null) {
                        continue;
                    }

                    $isBefore = $inclusive ? $child->occurred_at->lte($cutoff) : $child->occurred_at->lt($cutoff);

                    if ($isBefore) {
                        $net += (int) $child->payout_minor;
                    }
                }

                $paid = 0;
                $reversedAt = null;

                foreach ($payments->get((string) $root->getKey(), collect()) as $payment) {
                    $isBefore = $inclusive ? $payment->confirmed_at->lte($cutoff) : $payment->confirmed_at->lt($cutoff);

                    if ($isBefore) {
                        $paid += (int) $payment->amount_minor;
                    }
                }

                if ($root->payout_operator === PayoutOperator::AffiliateLedger && $this->payoutEvidence !== null) {
                    $sourceReference = LedgerSourceRef::forLeg($root->link_id, $root->coupon_code, (string) $root->offer_id, $root->site_id);
                    $readerEvidence = $this->payoutEvidence->payoutsForObligation($affiliateId, (string) $root->getKey(), (string) $root->external_reference, $currency, $sourceReference, $root->managed_program_id);

                    if ($readerEvidence === null) {
                        throw new RuntimeException('AffiliateLedger payout evidence cannot be attested for statement period edges.');
                    }

                    foreach ($readerEvidence as $evidence) {
                        $isBefore = $inclusive ? $evidence->paidAt->lte($cutoff) : $evidence->paidAt->lt($cutoff);

                        if ($isBefore) {
                            $paid += $evidence->amountMinor;
                        }
                    }
                }

                foreach ($children->get((string) $root->getKey(), collect()) as $child) {
                    if (! $child instanceof NetworkConversionLeg) {
                        continue;
                    }

                    if ($child->adjustment_sequence === null && $child->status === LegStatus::Reversed && isset($child->metadata['reverses_id'])) {
                        $isBefore = $inclusive ? $child->occurred_at->lte($cutoff) : $child->occurred_at->lt($cutoff);

                        if ($isBefore) {
                            $reversedAt = $child->occurred_at;
                        }
                    }
                }

                if ($reversedAt !== null) {
                    continue;
                }

                $total += max(0, max(0, $net) - $paid);
            }

            return $total;
        };

        $opening = $asOfOutstanding($periodStart, false);
        $earned = 0;
        $reversed = 0;

        foreach ($roots as $root) {
            if ($root->occurred_at->betweenIncluded($periodStart, $periodEnd)) {
                $earned += (int) $root->payout_minor;
            }
        }

        foreach ($children as $group) {
            foreach ($group as $child) {
                if ($child->adjustment_sequence !== null) {
                    if ($child->occurred_at->betweenIncluded($periodStart, $periodEnd)) {
                        $earned += (int) $child->payout_minor;
                    }

                    continue;
                }

                if ($child->status === LegStatus::Reversed && isset($child->metadata['reverses_id']) && $child->occurred_at->betweenIncluded($periodStart, $periodEnd)) {
                    $reversed += abs((int) $child->payout_minor);
                }
            }
        }

        $reversedByPeriodEnd = [];

        foreach ($children as $group) {
            foreach ($group as $child) {
                if ($child->adjustment_sequence === null && $child->status === LegStatus::Reversed
                    && isset($child->metadata['reverses_id']) && $child->occurred_at->lte($periodEnd)) {
                    $reversedByPeriodEnd[(string) $child->parent_leg_id] = true;
                }
            }
        }

        $paidInPeriod = 0;

        foreach ($payments as $group) {
            foreach ($group as $payment) {
                if (in_array((string) $payment->leg_id, $rootIds, true) && ! isset($reversedByPeriodEnd[(string) $payment->leg_id]) && $payment->confirmed_at->betweenIncluded($periodStart, $periodEnd)) {
                    $paidInPeriod += (int) $payment->amount_minor;
                }
            }
        }

        foreach ($roots as $root) {
            if ($root->payout_operator !== PayoutOperator::AffiliateLedger || isset($reversedByPeriodEnd[(string) $root->getKey()])) {
                continue;
            }

            $sourceReference = LedgerSourceRef::forLeg($root->link_id, $root->coupon_code, (string) $root->offer_id, $root->site_id);
            $readerEvidence = $this->payoutEvidence?->payoutsForObligation($affiliateId, (string) $root->getKey(), (string) $root->external_reference, $currency, $sourceReference, $root->managed_program_id);

            if ($readerEvidence === null) {
                throw new RuntimeException('AffiliateLedger payout evidence cannot be attested for statement period.');
            }

            foreach ($readerEvidence as $evidence) {
                if ($evidence->paidAt->betweenIncluded($periodStart, $periodEnd)) {
                    $paidInPeriod += $evidence->amountMinor;
                }
            }
        }

        $closing = $opening + $earned - $reversed - $paidInPeriod;
        $periodObligations = array_values(array_filter(
            $this->obligations($affiliateId, $currency),
            static fn (CreatorObligationReconciliation $obligation): bool => $obligation->occurredAt->betweenIncluded($periodStart, $periodEnd),
        ));

        return new CreatorEarningsStatement(
            affiliateId: $affiliateId,
            currency: $currency,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            openingOutstandingMinor: $opening,
            earnedMinor: $earned,
            reversedMinor: $reversed,
            verifiedPaidInPeriodMinor: $paidInPeriod,
            closingOutstandingMinor: $closing,
            obligations: $periodObligations,
        );
    }
}
