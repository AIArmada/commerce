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
use Illuminate\Support\Collection;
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

        $payouts = $query->get();
        $rows = [];

        foreach ($payouts as $payout) {
            $rows[] = new SettlementPayoutRow(
                reference: $payout->reference,
                payeeCode: (string) ($payout->getAttribute('settlement_payee_code') ?? $payout->payee_id),
                totalMinor: $payout->total_minor,
                currency: $payout->currency,
                status: $payout->status->getValue(),
                conversionCount: $payout->conversion_count,
                createdAt: $payout->created_at?->format('Y-m-d H:i:s'),
            );
        }

        return ['rows' => $rows, 'report' => $this->summarizePayouts($payouts, $startDate, $endDate, $period)];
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

        return $this->summarizePayouts($query->get(), $startDate, $endDate, $period);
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

        $payouts = $query->orderBy('currency')->orderBy('reference')->orderBy('id')->get();

        if ($payouts->count() !== count($ids)) {
            throw new AuthorizationException('One or more payouts are not accessible.');
        }

        return $this->summarizePayouts($payouts, $startDate, $endDate, $period);
    }

    /**
     * Settlement summary over an explicit payout set: per-currency legs
     * plus one labeled converted total with rate provenance.
     *
     * @param  Collection<int, AffiliatePayout>  $payouts
     * @return array<string, mixed>
     */
    private function summarizePayouts(Collection $payouts, ?string $startDate, ?string $endDate, ReportingValuationPeriod $period): array
    {
        $byStatus = $payouts->groupBy(fn (AffiliatePayout $item): string => $item->status->getValue())->map->count();
        $completed = $payouts->filter(fn (AffiliatePayout $item): bool => $item->status->equals(CompletedPayout::class));
        $failed = $payouts->filter(fn (AffiliatePayout $item): bool => $item->status->equals(FailedPayout::class));
        $byCurrency = $payouts
            ->groupBy(fn (AffiliatePayout $item): string => mb_strtoupper((string) $item->currency))
            ->map(fn (Collection $group): array => [
                'count' => $group->count(),
                'total_minor' => MoneyNormalizer::sumMinor($group->pluck('total_minor')),
            ])
            ->all();

        $summary = $this->summarizeAmounts($payouts, $completed, $failed, $period->valuationDate);

        $payoutOwners = [];

        foreach ($payouts as $payout) {
            $payoutOwners[$payout->id] = ['owner_type' => $payout->owner_type, 'owner_id' => $payout->owner_id];
        }

        $conversionTotals = $this->conversions->reportTotals($payoutOwners, spl_object_id((new AffiliatePayout)->getConnection()));

        return [
            'period' => ['start' => $startDate, 'end' => $endDate, 'observed_until' => $period->observedUntil->format('Y-m-d\TH:i:s.uP')],
            'summary' => [
                'total_payouts' => $payouts->count(),
                'total_amount_minor' => $summary['total'],
                'completed_amount_minor' => $summary['completed'],
                'failed_amount_minor' => $summary['failed'],
                'pending_amount_minor' => $summary['pending'],
                'currency' => $summary['currency'],
                'converted' => $summary['converted'],
                'conversion' => $summary['conversion'],
            ],
            'by_status' => $byStatus->all(),
            'by_currency' => $byCurrency,
            'discrepancies' => $this->findDiscrepancies($payouts, $conversionTotals),
            'currency_mismatches' => $this->findCurrencyMismatches($payouts, $conversionTotals),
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
     * Fold payout amounts without blending currencies: single-currency sets
     * pass raw sums through, mixed sets convert to the package default, and
     * legs without a rate null the whole total instead of guessing.
     *
     * @param  Collection<int, AffiliatePayout>  $payouts
     * @param  Collection<int, AffiliatePayout>  $completed
     * @param  Collection<int, AffiliatePayout>  $failed
     * @return array{total: int|null, completed: int|null, failed: int|null, pending: int|null, currency: string, converted: bool}
     */
    /**
     * @return array{total: int|null, completed: int|null, failed: int|null, pending: int|null, currency: string, converted: bool, conversion: array{currency: string, as_of: string|null, source: string|null, rate_dates: array<string, string|null>|null}|null}
     */
    private function summarizeAmounts(Collection $payouts, Collection $completed, Collection $failed, ?DateTimeInterface $asOf = null): array
    {
        $default = mb_strtoupper((string) config('affiliates.currency.default', 'MYR'));
        $currencies = $payouts
            ->map(fn (AffiliatePayout $payout): string => mb_strtoupper((string) $payout->currency))
            ->unique()
            ->values();

        if ($currencies->count() <= 1) {
            $total = MoneyNormalizer::sumMinor($payouts->pluck('total_minor'));
            $completedAmount = MoneyNormalizer::sumMinor($completed->pluck('total_minor'));
            $failedAmount = MoneyNormalizer::sumMinor($failed->pluck('total_minor'));

            return [
                'total' => $total,
                'completed' => $completedAmount,
                'failed' => $failedAmount,
                'pending' => MoneyNormalizer::subtractMinor($total, $completedAmount, $failedAmount),
                'currency' => $currencies->first() ?? $default,
                'converted' => false,
                'conversion' => null,
            ];
        }

        $converter = $this->converter->forReport();
        $amounts = $this->amountsByCurrency($payouts);
        $totalResult = $converter->totalMinorResult($amounts, $default, $asOf);
        $total = $totalResult['amount_minor'];
        $completedAmount = $converter->totalMinor($this->amountsByCurrency($completed), $default, $asOf);
        $failedAmount = $converter->totalMinor($this->amountsByCurrency($failed), $default, $asOf);
        if ($total === null || $completedAmount === null || $failedAmount === null) {
            $total = null;
            $completedAmount = null;
            $failedAmount = null;
            $pending = null;
            $converted = false;
        } else {
            $pending = MoneyNormalizer::subtractMinor($total, $completedAmount, $failedAmount);
            $converted = true;
        }

        return [
            'total' => $total,
            'completed' => $completedAmount,
            'failed' => $failedAmount,
            'pending' => $pending,
            'currency' => $default,
            'converted' => $converted,
            'conversion' => $converted ? $totalResult['conversion'] : null,
        ];
    }

    /**
     * @param  Collection<int, AffiliatePayout>  $payouts
     * @return array<string, int>
     */
    private function amountsByCurrency(Collection $payouts): array
    {
        $byCurrency = [];

        foreach ($payouts as $payout) {
            $currency = mb_strtoupper((string) $payout->currency);

            $byCurrency[$currency] = MoneyNormalizer::addMinor($byCurrency[$currency] ?? 0, $payout->total_minor);
        }

        return $byCurrency;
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
     * @param  array<string, array{total_minor: int, currencies: list<string>, count: int}>  $conversionTotals
     * @return list<array<string, string>>
     */
    private function findCurrencyMismatches(Collection $payouts, array $conversionTotals): array
    {
        $mismatches = [];

        foreach ($payouts as $payout) {
            $expected = mb_strtoupper((string) $payout->currency);
            $actual = $conversionTotals[$payout->id]['currencies'] ?? [];

            if ($actual !== [$expected]) {
                $mismatches[] = [
                    'payout_id' => (string) $payout->id,
                    'payout_currency' => $expected,
                    'conversion_currencies' => implode(',', $actual),
                ];
            }
        }

        return $mismatches;
    }

    /**
     * @param  array<string, array{total_minor: int, currencies: list<string>, count: int}>  $conversionTotals
     * @return list<array<string, int|string>>
     */
    private function findDiscrepancies(Collection $payouts, array $conversionTotals): array
    {
        $discrepancies = [];

        foreach ($payouts as $payout) {
            $linkedAmount = $conversionTotals[$payout->id]['total_minor'] ?? 0;

            if ($linkedAmount !== $payout->total_minor) {
                $discrepancies[] = [
                    'payout_id' => (string) $payout->id,
                    'payout_amount_minor' => $payout->total_minor,
                    'linked_commissions_minor' => $linkedAmount,
                    'difference_minor' => $payout->total_minor - $linkedAmount,
                ];
            }
        }

        return $discrepancies;
    }
}
