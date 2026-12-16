<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Data\CreatorCommercialSummary;
use AIArmada\AffiliateNetwork\Data\CreatorEarningsBreakdown;
use AIArmada\AffiliateNetwork\Data\CreatorEarningsStatement;
use AIArmada\AffiliateNetwork\Data\CreatorObligationReconciliation;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\CreatorPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use Carbon\CarbonImmutable;

final class CreatorCommercialSummaryQuery
{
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
        $currencies = array_unique(array_merge(
            $rows->pluck('currency')->map(static fn (mixed $v): string => (string) $v)->all(),
            array_keys($outstanding),
        ));

        foreach ($obligations as $obligation) {
            $currency = $obligation->currency;
            $outstanding[$currency] = ($outstanding[$currency] ?? 0) + $obligation->outstandingMinor;

            if ($obligation->partialPaid) {
                $partial[$currency] = ($partial[$currency] ?? 0) + $obligation->verifiedPaidMinor;
            }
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
                verifiedPaidMinor: (int) ($paid[$currency] ?? 0),
                outstandingMinor: (int) ($outstanding[$currency] ?? 0),
                partialPaidMinor: (int) ($partial[$currency] ?? 0),
                unmatchedPaymentMinor: (int) ($unmatched[$currency] ?? 0),
                duplicatePaymentCount: (int) ($duplicateCounts[$currency] ?? 0),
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
        $payments = $rootIds === [] ? collect() : CreatorPayment::query()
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

            $paid = 0;
            $references = [];

            foreach ($payments->get($rootKey, collect()) as $payment) {
                if (mb_strtoupper((string) $payment->currency) === $currencyCode) {
                    $paid += (int) $payment->amount_minor;
                    $references[] = (string) $payment->reference;
                }
            }

            $obligationStatus = in_array($root->status, [LegStatus::Pending, LegStatus::Posted], true);
            $net = $obligationStatus ? max(0, $net) : 0;
            $allocatedPaid = min($paid, $net);
            $outstanding = max(0, $net - $allocatedPaid);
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
                partialPaid: $allocatedPaid > 0 && $allocatedPaid < $net,
                occurredAt: $root->occurred_at,
                fulfilledAt: $root->fulfilled_at,
                agreementId: $root->agreement_id,
                agreementVersion: $root->agreement_version,
                paymentReferences: $references,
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

        foreach ($this->obligations($affiliateId, $currency) as $obligation) {
            $key = $obligation->siteId . '|' . $obligation->offerId . '|' . $obligation->payoutOperator->value;
            $grouped[$key] ??= ['count' => 0, 'net' => 0, 'paid' => 0, 'outstanding' => 0];
            $grouped[$key]['count']++;
            $grouped[$key]['net'] += $obligation->netPayoutMinor;
            $grouped[$key]['paid'] += $obligation->verifiedPaidMinor;
            $grouped[$key]['outstanding'] += $obligation->outstandingMinor;
        }

        $result = [];

        foreach ($this->obligations($affiliateId, $currency) as $obligation) {
            $key = $obligation->siteId . '|' . $obligation->offerId . '|' . $obligation->payoutOperator->value;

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
        $all = $this->obligations($affiliateId, $currency);
        $period = [];
        $opening = 0;
        $earned = 0;
        $reversed = 0;
        $closing = 0;

        foreach ($all as $obligation) {
            $closing += $obligation->outstandingMinor;

            if ($obligation->occurredAt->lt($periodStart)) {
                $opening += $obligation->outstandingMinor;

                continue;
            }

            if ($obligation->occurredAt->gt($periodEnd)) {
                continue;
            }

            $period[] = $obligation;

            if (in_array($obligation->statusBucket, ['pending', 'payable', 'ledger_fulfilled', 'paid'], true)) {
                $earned += $obligation->netPayoutMinor;
            }

            if ($obligation->statusBucket === 'reversed') {
                $reversed += $obligation->commissionMinor;
            }
        }

        $obligationIds = array_map(static fn (CreatorObligationReconciliation $obligation): string => $obligation->legId, $all);
        $paidInPeriod = $obligationIds === [] ? 0 : (int) CreatorPayment::query()->withoutOwnerScope()
            ->where('affiliate_id', $affiliateId)
            ->where('currency', $currency)
            ->whereIn('leg_id', $obligationIds)
            ->whereBetween('confirmed_at', [$periodStart, $periodEnd])
            ->sum('amount_minor');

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
            obligations: $period,
        );
    }
}
