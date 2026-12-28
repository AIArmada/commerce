<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Queries;

use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Features\Conversions\Api\BalanceReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionIntegrity;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReferenceReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliation;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliationQueries;
use AIArmada\Affiliates\Features\Payouts\Api\SettlementPayoutRow;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutOperation;
use AIArmada\Affiliates\Features\Payouts\States\CancelledPayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\Features\Payouts\States\ProcessingPayout;
use AIArmada\CommerceSupport\Support\CurrencyConverter;
use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Support\ReportingValuationPeriod;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use LogicException;

final readonly class PayoutReconciliationQuery implements PayoutReconciliationQueries
{
    public function __construct(private CurrencyConverter $converter, private BalanceReader $balances, private PayoutConversionIntegrity $conversions, private ConversionStatisticsReader $statistics) {}

    /** @return list<string> */
    public function payoutIdsNeedingReconciliation(): array
    {
        $now = CarbonImmutable::now();

        return array_values(AffiliatePayout::query()
            ->whereIn('status', [ProcessingPayout::value(), PendingPayout::value()])
            ->where(static function ($query): void {
                $query->whereIn('affiliate_payout_operation_id', AffiliatePayoutOperation::query()->whereIn('status', ['submitting', 'submitted', 'unknown'])->select('id'))
                    ->orWhereNotNull('external_reference');
            })
            ->where('updated_at', '<=', $now->subMinutes(5))
            ->where(static fn ($query) => $query->whereNull('affiliate_payout_operation_id')->orWhereNotIn('affiliate_payout_operation_id', AffiliatePayoutOperation::query()
                ->where(static function ($operation) use ($now): void {
                    $operation->where(static fn ($processing) => $processing
                        ->whereIn('status', ['submitting', 'submitted', 'unknown', 'reversing'])
                        ->where('lease_expires_at', '>', $now))
                        ->orWhereIn('status', ['reversing', 'reversed'])
                        ->orWhere('last_error_code', PayoutReconciliation::COMPLETION_BLOCKED_CODE);
                })
                ->select('id')))
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function settlementExport(?string $startDate = null, ?string $endDate = null): array
    {
        $model = new AffiliatePayout;
        $connection = $model->getConnection();
        $identity = app(MerchantIdentity::class)->ownerTable();

        if ($identity->connectionIdentity !== spl_object_id($connection)) {
            throw new LogicException('Settlement export requires a shared affiliate database connection.');
        }

        $table = $model->getTable();
        $affiliate = 'settlement_affiliate';
        $morph = app(AffiliateProfileReader::class)->morphType();
        $includeGlobal = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();

        $query = AffiliatePayout::query()->forOwner(includeGlobal: $includeGlobal)
            ->leftJoin($identity->table . ' as ' . $affiliate, static function (JoinClause $join) use ($table, $affiliate, $identity, $morph): void {
                $join->on($table . '.payee_id', '=', $affiliate . '.' . $identity->keyColumn)
                    ->where($table . '.payee_type', '=', $morph);

                if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
                    foreach (['owner_type', 'owner_id'] as $column) {
                        $left = $table . '.' . $column;
                        $right = $affiliate . '.' . $column;
                        $join->where(static fn ($match) => $match->whereColumn($left, $right)
                            ->orWhere(static fn ($both) => $both->whereNull($left)->whereNull($right)));
                    }
                }
            })
            ->select($table . '.*', $affiliate . '.code as settlement_payee_code')
            ->orderBy($table . '.currency')->orderBy($table . '.reference')->orderBy($table . '.id');

        if ($startDate !== null) {
            $query->where($table . '.created_at', '>=', $startDate);
        }

        $period = $this->valuationPeriod($endDate);
        $query->where($table . '.created_at', '<=', $period->observedUntil->format('Y-m-d H:i:s.uP'));
        $rows = [];
        $report = $this->summarizePayouts($query, $startDate, $endDate, $period, function (AffiliatePayout $payout) use (&$rows): void {
            $rows[] = new SettlementPayoutRow(
                reference: $payout->reference,
                payeeCode: (string) ($payout->getAttribute('settlement_payee_code') ?? $payout->payee_id),
                totalMinor: $payout->total_minor,
                currency: $payout->currency,
                status: $payout->status->getValue(),
                conversionCount: $payout->conversion_count,
                createdAt: $payout->created_at?->format('Y-m-d H:i:s'),
            );
        });

        return ['rows' => $rows, 'report' => $report];
    }

    /** @return array<string, mixed> */
    public function generateReport(?string $startDate = null, ?string $endDate = null): array
    {
        $query = AffiliatePayout::query()->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal());

        if ($startDate !== null) {
            $query->where('created_at', '>=', $startDate);
        }

        $period = $this->valuationPeriod($endDate);
        $query->where('created_at', '<=', $period->observedUntil->format('Y-m-d H:i:s.uP'));

        $query->orderBy('currency')->orderBy('reference')->orderBy('id');

        return $this->summarizePayouts($query, $startDate, $endDate, $period);
    }

    public function summarizePayoutIds(array $payoutIds, ?string $startDate = null, ?string $endDate = null, bool $includeGlobal = false): array
    {
        $ids = array_values(array_unique($payoutIds));

        foreach ($ids as $id) {
            if (! Str::isUuid($id)) {
                throw new AuthorizationException('One or more payouts are not accessible.');
            }
        }

        $period = $this->valuationPeriod($endDate);
        $query = AffiliatePayout::query()->forOwner(OwnerContext::CURRENT, $includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal())->whereKey($ids)
            ->where('created_at', '<=', $period->observedUntil->format('Y-m-d H:i:s.uP'));

        if ($startDate !== null) {
            $query->where('created_at', '>=', $startDate);
        }

        $report = $this->summarizePayouts($query->orderBy('currency')->orderBy('reference')->orderBy('id'), $startDate, $endDate, $period);

        if ($report['summary']['total_payouts'] !== count($ids)) {
            throw new AuthorizationException('One or more payouts are not accessible.');
        }

        return $report;
    }

    /**
     * @param  Builder<AffiliatePayout>  $query
     * @param  (callable(AffiliatePayout): void)|null  $onPayout
     * @return array<string, mixed>
     */
    private function summarizePayouts(Builder $query, ?string $startDate, ?string $endDate, ReportingValuationPeriod $period, ?callable $onPayout = null): array
    {
        $byStatus = [];
        $byCurrency = [];
        $totalsByCurrency = [];
        $completedByCurrency = [];
        $failedByCurrency = [];
        $pendingByCurrency = [];
        $payoutOwners = [];
        $payoutFacts = [];
        $count = 0;

        foreach ($query->cursor() as $payout) {
            $status = $payout->status->getValue();
            $currency = mb_strtoupper((string) $payout->currency);
            $totalMinor = (int) $payout->total_minor;
            $id = (string) $payout->getKey();
            $released = $payout->status->equals(FailedPayout::class) || $payout->status->equals(CancelledPayout::class);

            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
            $byCurrency[$currency] ??= ['count' => 0, 'total_minor' => 0];
            $byCurrency[$currency]['count']++;
            $byCurrency[$currency]['total_minor'] = MoneyNormalizer::addMinor($byCurrency[$currency]['total_minor'], $totalMinor);
            $totalsByCurrency[$currency] = MoneyNormalizer::addMinor($totalsByCurrency[$currency] ?? 0, $totalMinor);

            if ($payout->status->equals(CompletedPayout::class)) {
                $completedByCurrency[$currency] = MoneyNormalizer::addMinor($completedByCurrency[$currency] ?? 0, $totalMinor);
            }

            if ($payout->status->equals(FailedPayout::class)) {
                $failedByCurrency[$currency] = MoneyNormalizer::addMinor($failedByCurrency[$currency] ?? 0, $totalMinor);
            }

            if ($payout->status->equals(PendingPayout::class) || $payout->status->equals(ProcessingPayout::class)) {
                $pendingByCurrency[$currency] = MoneyNormalizer::addMinor($pendingByCurrency[$currency] ?? 0, $totalMinor);
            }

            $payoutOwners[$id] = ['owner_type' => $payout->owner_type, 'owner_id' => $payout->owner_id];
            $payoutFacts[$id] = [
                'id' => $id,
                'total_minor' => $totalMinor,
                'currency' => $currency,
                'released' => $released,
            ];
            $count++;

            if ($onPayout !== null) {
                $onPayout($payout);
            }
        }

        $summary = $this->summarizeAmounts($totalsByCurrency, $completedByCurrency, $failedByCurrency, $pendingByCurrency, $period->valuationDate);
        $conversionTotals = $this->conversions->reportTotals($payoutOwners, spl_object_id((new AffiliatePayout)->getConnection()));

        return [
            'period' => ['start' => $startDate, 'end' => $endDate, 'observed_until' => $period->observedUntil->format('Y-m-d\TH:i:s.uP')],
            'summary' => [
                'total_payouts' => $count,
                'total_amount_minor' => $summary['total'],
                'completed_amount_minor' => $summary['completed'],
                'failed_amount_minor' => $summary['failed'],
                'pending_amount_minor' => $summary['pending'],
                'currency' => $summary['currency'],
                'converted' => $summary['converted'],
                'conversion' => $summary['conversion'],
            ],
            'by_status' => $byStatus,
            'by_currency' => $byCurrency,
            'discrepancies' => $this->findDiscrepancies($payoutFacts, $conversionTotals),
            'currency_mismatches' => $this->findCurrencyMismatches($payoutFacts, $conversionTotals),
        ];
    }

    private function valuationPeriod(?string $endDate): ReportingValuationPeriod
    {
        $end = $endDate === null ? null : CarbonImmutable::parse($endDate);

        if ($end !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $endDate) === 1) {
            $end = $end->endOfDay();
        }

        return ReportingValuationPeriod::endingAt($end);
    }

    /**
     * @param  array<string, int>  $totalsByCurrency
     * @param  array<string, int>  $completedByCurrency
     * @param  array<string, int>  $failedByCurrency
     * @param  array<string, int>  $pendingByCurrency
     * @return array{total: int|null, completed: int|null, failed: int|null, pending: int|null, currency: string, converted: bool, conversion: array{currency: string, as_of: string|null, source: string|null, rate_dates: array<string, string|null>|null}|null}
     */
    private function summarizeAmounts(array $totalsByCurrency, array $completedByCurrency, array $failedByCurrency, array $pendingByCurrency, ?DateTimeInterface $asOf = null): array
    {
        $default = mb_strtoupper((string) config('affiliates.currency.default', 'MYR'));
        $currencies = array_keys($totalsByCurrency);

        if (count($currencies) <= 1) {
            return [
                'total' => $this->sumMinorMap($totalsByCurrency),
                'completed' => $this->sumMinorMap($completedByCurrency),
                'failed' => $this->sumMinorMap($failedByCurrency),
                'pending' => $this->sumMinorMap($pendingByCurrency),
                'currency' => $currencies[0] ?? $default,
                'converted' => false,
                'conversion' => null,
            ];
        }

        $converter = $this->converter->forReport();
        $totalResult = $converter->totalMinorResult($totalsByCurrency, $default, $asOf);
        $total = $totalResult['amount_minor'];
        $completedAmount = $converter->totalMinor($completedByCurrency, $default, $asOf);
        $failedAmount = $converter->totalMinor($failedByCurrency, $default, $asOf);
        $pendingAmount = $converter->totalMinor($pendingByCurrency, $default, $asOf);

        if ($total === null || $completedAmount === null || $failedAmount === null || $pendingAmount === null) {
            $total = null;
            $completedAmount = null;
            $failedAmount = null;
            $pendingAmount = null;
            $converted = false;
        } else {
            $converted = true;
        }

        return [
            'total' => $total,
            'completed' => $completedAmount,
            'failed' => $failedAmount,
            'pending' => $pendingAmount,
            'currency' => $default,
            'converted' => $converted,
            'conversion' => $converted ? $totalResult['conversion'] : null,
        ];
    }

    /** @param array<string, int> $amounts */
    private function sumMinorMap(array $amounts): int
    {
        $sum = 0;

        foreach ($amounts as $amount) {
            $sum = MoneyNormalizer::addMinor($sum, $amount);
        }

        return $sum;
    }

    /** @return array<string, array<string, int|string|bool>> */
    public function auditAllAffiliateBalances(string $affiliateId): array
    {
        $identity = $this->assertAuditIdentity($affiliateId);
        $balances = $this->balances->forAffiliate($affiliateId);

        $audits = [];

        foreach ($balances as $balance) {
            $audits[$balance->payerReference . '|' . $balance->currency] = $this->auditBalance($affiliateId, $balance->currency, $balance->payerReference, $identity);
        }

        return $audits;
    }

    /** @return array<string, int|string|bool> */
    public function auditAffiliateBalance(string $affiliateId, string $currency, string $payerReference): array
    {
        return $this->auditBalance($affiliateId, $currency, $payerReference, $this->assertAuditIdentity($affiliateId));
    }

    private function assertAuditIdentity(string $affiliateId): int
    {
        $connection = (new AffiliatePayout)->getConnection();
        $identity = spl_object_id($connection);

        if ((new AffiliatePayoutOperation)->getConnection() !== $connection) {
            throw new LogicException('Balance reconciliation requires a shared database connection.');
        }

        if (app(AffiliateReferenceReader::class)->ownerReference($affiliateId, $identity) === null) {
            throw new ModelNotFoundException('Affiliate not found.');
        }

        return $identity;
    }

    /** @return array<string, int|string|bool> */
    private function auditBalance(string $affiliateId, string $currency, string $payerReference, int $connectionIdentity): array
    {
        $currency = mb_strtoupper($currency);
        $audit = $this->statistics->balanceAudit($affiliateId, $currency, $payerReference, $connectionIdentity);
        $approvedCommissions = $audit->approvedMinor;
        $directPaidClawbacks = $audit->directPaidClawbacksMinor;
        $completedPayoutConversions = 0;

        foreach (array_chunk(array_keys($audit->paidByPayout), 500) as $ids) {
            $completed = AffiliatePayout::query()->forOwner()
                ->whereKey($ids)
                ->where('status', CompletedPayout::value())
                ->where('payer_reference', $payerReference)
                ->whereRaw('UPPER(currency) = ?', [$currency])
                ->pluck('id');

            foreach ($completed as $id) {
                $completedPayoutConversions += $audit->paidByPayout[(string) $id];
            }
        }

        $reservedOperations = AffiliatePayoutOperation::query()
            ->where('affiliate_id', $affiliateId)
            ->where('payer_reference', $payerReference)
            ->whereRaw('UPPER(currency) = ?', [$currency])
            ->whereNotNull('payout_sequence')
            ->whereNull('funds_released_at');
        $paidOut = (int) (clone $reservedOperations)
            ->whereHas('payout', static fn (Builder $query): Builder => $query->where('status', CompletedPayout::value()))
            ->sum('amount_minor');
        $pendingPayouts = (int) (clone $reservedOperations)
            ->whereHas('payout', static fn (Builder $query): Builder => $query->whereIn('status', [PendingPayout::value(), ProcessingPayout::value()]))
            ->sum('amount_minor');
        $expectedAvailable = $approvedCommissions + $completedPayoutConversions - $paidOut - $pendingPayouts - $directPaidClawbacks;
        $actualAvailable = $this->balances->find($affiliateId, $currency, $payerReference)->availableMinor ?? 0;
        $discrepancy = $expectedAvailable - $actualAvailable;

        return [
            'affiliate_id' => $affiliateId,
            'payer_reference' => $payerReference,
            'currency' => $currency,
            'expected_available_minor' => $expectedAvailable,
            'actual_available_minor' => $actualAvailable,
            'discrepancy_minor' => $discrepancy,
            'has_discrepancy' => $discrepancy !== 0,
            'approved_commissions_minor' => $approvedCommissions,
            'completed_payout_conversions_minor' => $completedPayoutConversions,
            'direct_paid_clawbacks_minor' => $directPaidClawbacks,
            'paid_out_minor' => $paidOut,
            'pending_payouts_minor' => $pendingPayouts,
        ];
    }

    /**
     * @param  array<string, array{id: string, total_minor: int, currency: string, released: bool}>  $payouts
     * @param  array<string, array{total_minor: int, currencies: list<string>, count: int}>  $conversionTotals
     * @return list<array<string, string>>
     */
    private function findCurrencyMismatches(array $payouts, array $conversionTotals): array
    {
        $mismatches = [];

        foreach ($payouts as $payout) {
            if ($payout['released']) {
                continue;
            }

            $id = $payout['id'];
            $expected = $payout['currency'];
            $actual = $conversionTotals[$id]['currencies'] ?? [];

            if ($actual !== [$expected]) {
                $mismatches[] = [
                    'payout_id' => $id,
                    'payout_currency' => $expected,
                    'conversion_currencies' => implode(',', $actual),
                ];
            }
        }

        return $mismatches;
    }

    /**
     * @param  array<string, array{id: string, total_minor: int, currency: string, released: bool}>  $payouts
     * @param  array<string, array{total_minor: int, currencies: list<string>, count: int}>  $conversionTotals
     * @return list<array<string, int|string>>
     */
    private function findDiscrepancies(array $payouts, array $conversionTotals): array
    {
        $discrepancies = [];

        foreach ($payouts as $payout) {
            $id = $payout['id'];
            $linked = $conversionTotals[$id] ?? ['total_minor' => 0, 'count' => 0];
            $linkedAmount = (int) $linked['total_minor'];

            if ($payout['released']) {
                if ((int) $linked['count'] !== 0) {
                    $discrepancies[] = [
                        'payout_id' => $id,
                        'payout_amount_minor' => 0,
                        'linked_commissions_minor' => $linkedAmount,
                        'difference_minor' => -$linkedAmount,
                    ];
                }

                continue;
            }

            if ($linkedAmount !== $payout['total_minor']) {
                $discrepancies[] = [
                    'payout_id' => $id,
                    'payout_amount_minor' => $payout['total_minor'],
                    'linked_commissions_minor' => $linkedAmount,
                    'difference_minor' => $payout['total_minor'] - $linkedAmount,
                ];
            }
        }

        return $discrepancies;
    }
}
