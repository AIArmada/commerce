<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Collect\Queries;

use AIArmada\Chip\Data\DashboardMetrics;
use AIArmada\Chip\Data\RevenueMetrics;
use AIArmada\Chip\Data\TransactionMetrics;
use AIArmada\Chip\Features\Collect\Api\PurchaseAnalytics;
use AIArmada\Chip\Features\Collect\Models\ChipCustomerLink;
use AIArmada\Chip\Features\Collect\Models\Client;
use AIArmada\Chip\Features\Collect\Models\Payment;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class LocalAnalyticsService implements PurchaseAnalytics
{
    /** @var array<int, string> */
    private const SUCCESSFUL_REVENUE_STATUSES = ['paid', 'cleared', 'settled'];

    /** @var array<int, string> */
    private const REFUND_STATUSES = ['refunded'];

    private const GROSS_REVENUE_CONDITION = "status = 'refunded'";

    private const PARTIAL_REFUND_CONDITION = "(status = 'refunded' AND refundable_amount > 0)";

    public function getDashboardMetrics(CarbonImmutable $startDate, CarbonImmutable $endDate): DashboardMetrics
    {
        return new DashboardMetrics(
            revenue: $this->getRevenueMetrics($startDate, $endDate),
            transactions: $this->getTransactionMetrics($startDate, $endDate),
            paymentMethods: $this->getPaymentMethodBreakdown($startDate, $endDate),
            failures: $this->getFailureAnalysis($startDate, $endDate),
        );
    }

    public function getRevenueMetrics(CarbonImmutable $startDate, CarbonImmutable $endDate): RevenueMetrics
    {
        $metrics = Purchase::query()
            ->forOwner()
            ->withoutIdempotencyStubs()
            ->whereBetween('created_on', [$startDate->timestamp, $endDate->timestamp])
            ->toBase()
            ->selectRaw('
                SUM(CASE WHEN (status IN (?, ?, ?) OR ' . self::GROSS_REVENUE_CONDITION . ') THEN total_minor ELSE 0 END) as revenue,
                SUM(CASE WHEN status IN (?) THEN refund_amount_minor ELSE 0 END) as refunds,
                COUNT(CASE WHEN (status IN (?, ?, ?) OR ' . self::GROSS_REVENUE_CONDITION . ') THEN 1 END) as paid_count,
                AVG(CASE WHEN (status IN (?, ?, ?) OR ' . self::GROSS_REVENUE_CONDITION . ') THEN total_minor END) as avg_transaction
            ', [
                ...self::SUCCESSFUL_REVENUE_STATUSES,
                ...self::REFUND_STATUSES,
                ...self::SUCCESSFUL_REVENUE_STATUSES,
                ...self::SUCCESSFUL_REVENUE_STATUSES,
            ])
            ->first();

        $periodLength = $startDate->diffInDays($endDate);
        $previousStart = $startDate->subDays($periodLength + 1);
        $previousEnd = $startDate->subDay();

        $previous = Purchase::query()
            ->forOwner()
            ->withoutIdempotencyStubs()
            ->whereBetween('created_on', [$previousStart->timestamp, $previousEnd->timestamp])
            ->where(function ($query): void {
                $query->whereIn('status', [...self::SUCCESSFUL_REVENUE_STATUSES, ...self::REFUND_STATUSES]);
            })
            ->sum('total_minor');

        $currentRevenue = $metrics->revenue ?? 0;
        $growthRate = $previous > 0
            ? (($currentRevenue - $previous) / $previous) * 100
            : ($currentRevenue > 0 ? 100 : 0);

        return new RevenueMetrics(
            grossRevenue: (int) $currentRevenue,
            refunds: (int) ($metrics->refunds ?? 0),
            netRevenue: (int) $currentRevenue - (int) ($metrics->refunds ?? 0),
            transactionCount: (int) ($metrics->paid_count ?? 0),
            averageTransaction: (float) ($metrics->avg_transaction ?? 0),
            growthRate: round($growthRate, 2),
        );
    }

    public function getTransactionMetrics(CarbonImmutable $startDate, CarbonImmutable $endDate): TransactionMetrics
    {
        $metrics = Purchase::query()
            ->forOwner()
            ->withoutIdempotencyStubs()
            ->whereBetween('created_on', [$startDate->timestamp, $endDate->timestamp])
            ->toBase()
            ->selectRaw('
                COUNT(*) as total,
                SUM(CASE WHEN (status IN (?, ?, ?) OR ' . self::PARTIAL_REFUND_CONDITION . ") THEN 1 ELSE 0 END) as successful,
                SUM(CASE WHEN status IN ('error', 'blocked') THEN 1 ELSE 0 END) as failed,
                SUM(CASE WHEN status IN ('created', 'sent', 'viewed', 'overdue', 'pending_execute', 'pending_charge', 'hold', 'preauthorized', 'pending_capture', 'pending_release', 'pending_refund') THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status IN (?) THEN 1 ELSE 0 END) as refunded
            ", [
                ...self::SUCCESSFUL_REVENUE_STATUSES,
                ...self::REFUND_STATUSES,
            ])
            ->first();

        $total = $metrics->total ?? 0;
        $successful = $metrics->successful ?? 0;
        $successRate = $total > 0 ? round($successful / $total * 100, 2) : 0;

        return new TransactionMetrics(
            total: (int) $total,
            successful: (int) $successful,
            failed: (int) ($metrics->failed ?? 0),
            pending: (int) ($metrics->pending ?? 0),
            refunded: (int) ($metrics->refunded ?? 0),
            successRate: $successRate,
        );
    }

    /**
     * Payment method breakdown from local data.
     *
     * @return array<int, array{method: string, attempts: int, successful: int, success_rate: float, revenue: int}>
     */
    public function getPaymentMethodBreakdown(CarbonImmutable $startDate, CarbonImmutable $endDate): array
    {
        return Purchase::query()
            ->forOwner()
            ->withoutIdempotencyStubs()
            ->whereBetween('created_on', [$startDate->timestamp, $endDate->timestamp])
            ->toBase()
            ->selectRaw("
                COALESCE(payment_method, 'unknown') as payment_method,
                COUNT(*) as total_attempts,
                SUM(CASE WHEN (status IN (?, ?, ?) OR " . self::PARTIAL_REFUND_CONDITION . ') THEN 1 ELSE 0 END) as successful,
                SUM(CASE WHEN (status IN (?, ?, ?) OR ' . self::GROSS_REVENUE_CONDITION . ') THEN total_minor ELSE 0 END) as revenue
            ', [
                ...self::SUCCESSFUL_REVENUE_STATUSES,
                ...self::SUCCESSFUL_REVENUE_STATUSES,
            ])
            ->groupBy('payment_method')
            ->get()
            ->map(fn (object $row): array => [
                'method' => (string) $row->payment_method,
                'attempts' => (int) $row->total_attempts,
                'successful' => (int) $row->successful,
                'success_rate' => (int) $row->total_attempts > 0
                    ? round(((int) $row->successful) / ((int) $row->total_attempts) * 100, 2)
                    : 0,
                'revenue' => (int) $row->revenue,
            ])
            ->sortByDesc('revenue')
            ->values()
            ->toArray();
    }

    /**
     * Failure analysis from local data.
     *
     * @return array<int, array{reason: string, count: int, lost_revenue: int}>
     */
    public function getFailureAnalysis(CarbonImmutable $startDate, CarbonImmutable $endDate): array
    {
        return Purchase::query()
            ->forOwner()
            ->withoutIdempotencyStubs()
            ->whereBetween('created_on', [$startDate->timestamp, $endDate->timestamp])
            ->whereIn('status', ['error', 'blocked'])
            ->toBase()
            ->selectRaw("
                COALESCE(failure_reason, 'Unknown') as failure_reason,
                COUNT(*) as count,
                SUM(total_minor) as lost_revenue
            ")
            ->groupBy('failure_reason')
            ->orderByDesc('count')
            ->get()
            ->map(fn (object $row): array => [
                'reason' => (string) $row->failure_reason,
                'count' => (int) $row->count,
                'lost_revenue' => (int) ($row->lost_revenue ?? 0),
            ])
            ->toArray();
    }

    /**
     * Revenue trend for charts.
     *
     * Uses database-agnostic date truncation via PHP grouping.
     *
     * @return array<int, array{period: string, count: int, revenue: int}>
     */
    public function getRevenueTrend(CarbonImmutable $startDate, CarbonImmutable $endDate, string $groupBy = 'day'): array
    {
        /** @var array<string, array{count: int, revenue: int}> $buckets */
        $buckets = [];

        Purchase::query()
            ->forOwner()
            ->withoutIdempotencyStubs()
            ->whereBetween('created_on', [$startDate->timestamp, $endDate->timestamp])
            ->where(function ($query): void {
                $query->whereIn('status', [...self::SUCCESSFUL_REVENUE_STATUSES, ...self::REFUND_STATUSES]);
            })
            ->select(['id', 'created_on', 'total_minor'])
            ->chunkById(1000, function ($purchases) use (&$buckets, $groupBy): void {
                foreach ($purchases as $purchase) {
                    $period = $this->formatPeriod($purchase->created_on, $groupBy);

                    $buckets[$period] ??= ['count' => 0, 'revenue' => 0];
                    $buckets[$period]['count']++;
                    $buckets[$period]['revenue'] += (int) $purchase->total_minor;
                }
            });

        ksort($buckets);

        return collect($buckets)
            ->map(fn (array $bucket, string $period): array => [
                'period' => $period,
                'count' => $bucket['count'],
                'revenue' => $bucket['revenue'],
            ])
            ->values()
            ->toArray();
    }

    public function purchaseModelClass(): string
    {
        return Purchase::class;
    }

    public function purchaseAccessibleForCurrentOwner(string $purchaseId): bool
    {
        if (! OwnerScopeConfigFactory::forModelClass(Purchase::class)->enabled) {
            return true;
        }

        return Purchase::query()
            ->forOwner(OwnerContext::CURRENT, false)
            ->whereKey($purchaseId)
            ->exists();
    }

    public function paymentModelClass(): string
    {
        return Payment::class;
    }

    public function clientModelClass(): string
    {
        return Client::class;
    }

    public function customerLinkModelClass(): string
    {
        return ChipCustomerLink::class;
    }

    public function purchaseStatusColor(?string $status): string
    {
        $purchase = new Purchase;
        $purchase->forceFill(['status' => $status]);

        return $purchase->statusColor();
    }

    public function purchaseStatusBadge(?string $status): string
    {
        $purchase = new Purchase;
        $purchase->forceFill(['status' => $status]);

        return $purchase->statusBadge();
    }

    public function purchasePaidAt(string $purchaseId): ?CarbonImmutable
    {
        $purchase = Purchase::query()
            ->forOwner()
            ->find($purchaseId);

        if ($purchase === null) {
            return null;
        }

        $paidOn = $purchase->payments()
            ->whereNotNull('paid_on')
            ->orderByDesc('paid_on')
            ->value('paid_on');

        return is_numeric($paidOn) ? CarbonImmutable::createFromTimestampUTC((int) $paidOn) : null;
    }

    /**
     * @return array<string, string>
     */
    public function clientCountryOptions(): array
    {
        return Client::query()
            ->forOwner()
            ->select('country')
            ->distinct()
            ->whereNotNull('country')
            ->orderBy('country')
            ->pluck('country', 'country')
            ->mapWithKeys(fn (string $country): array => [$country => mb_strtoupper($country)])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function paymentCurrencyOptions(): array
    {
        return Payment::query()
            ->forOwner()
            ->select('currency')
            ->distinct()
            ->orderBy('currency')
            ->pluck('currency', 'currency')
            ->filter()
            ->all();
    }

    public function revenueSince(CarbonImmutable $since): int
    {
        return (int) Purchase::query()
            ->forOwner()
            ->whereIn('status', self::SUCCESSFUL_REVENUE_STATUSES)
            ->where('is_test', false)
            ->where('created_on', '>=', $since->getTimestamp())
            ->sum(DB::raw(self::totalMinorExpression()));
    }

    public function purchaseSuccessRate(): float
    {
        $successful = Purchase::query()
            ->forOwner()
            ->whereIn('status', ['paid', 'cleared', 'settled'])
            ->where('is_test', false)
            ->count();

        $failed = Purchase::query()
            ->forOwner()
            ->whereIn('status', ['error', 'blocked', 'cancelled', 'released', 'expired', 'chargeback'])
            ->where('is_test', false)
            ->count();

        $total = $successful + $failed;

        if ($total === 0) {
            return 100.0;
        }

        return round(($successful / $total) * 100, 1);
    }

    /**
     * @return array{active_tokens: int, token_purchases: int, token_revenue: int}
     */
    public function tokenStats(): array
    {
        $activeTokens = Purchase::query()
            ->forOwner()
            ->whereNotNull('recurring_token')
            ->whereIn('status', self::SUCCESSFUL_REVENUE_STATUSES)
            ->distinct('recurring_token')
            ->count();

        $tokenPurchases = Purchase::query()
            ->forOwner()
            ->whereNotNull('recurring_token')
            ->whereIn('status', self::SUCCESSFUL_REVENUE_STATUSES)
            ->count();

        $tokenRevenue = (int) Purchase::query()
            ->forOwner()
            ->whereNotNull('recurring_token')
            ->whereIn('status', self::SUCCESSFUL_REVENUE_STATUSES)
            ->sum(DB::raw(self::totalMinorExpression()));

        return [
            'active_tokens' => $activeTokens,
            'token_purchases' => $tokenPurchases,
            'token_revenue' => $tokenRevenue,
        ];
    }

    /**
     * @return array<string, array{count: int, amount: int}>
     */
    public function paymentMethodTotals(): array
    {
        $methodSql = self::paymentMethodKeyExpression();
        $totalSql = self::totalMinorExpression();

        $rows = Purchase::query()
            ->forOwner()
            ->whereIn('status', self::SUCCESSFUL_REVENUE_STATUSES)
            ->where('is_test', false)
            ->selectRaw("{$methodSql} AS method_key, COUNT(*) AS method_count, SUM({$totalSql}) AS method_amount")
            ->groupByRaw($methodSql)
            ->get();

        $breakdown = [];

        foreach ($rows as $row) {
            $method = $this->normalizePaymentMethod($row->getAttribute('method_key'));

            if (! isset($breakdown[$method])) {
                $breakdown[$method] = ['count' => 0, 'amount' => 0];
            }

            $breakdown[$method]['count'] += (int) $row->getAttribute('method_count');
            $breakdown[$method]['amount'] += (int) $row->getAttribute('method_amount');
        }

        return $breakdown;
    }

    /**
     * @return array<int, int>
     */
    public function revenueByDayOffset(CarbonImmutable $startDate, CarbonImmutable $endDate): array
    {
        $windowStart = (int) $startDate->getTimestamp();
        $offsetSql = 'FLOOR((created_on - ?) / 86400)';
        $totalSql = self::totalMinorExpression();

        $rows = Purchase::query()
            ->forOwner()
            ->whereIn('status', self::SUCCESSFUL_REVENUE_STATUSES)
            ->where('is_test', false)
            ->whereBetween('created_on', [$startDate->getTimestamp(), $endDate->getTimestamp()])
            ->selectRaw("{$offsetSql} AS day_offset, SUM({$totalSql}) AS day_revenue", [$windowStart])
            ->groupByRaw('1')
            ->get();

        $amountsByOffset = [];

        foreach ($rows as $row) {
            $offset = (int) $row->getAttribute('day_offset');

            if ($offset < 0 || $offset > 29) {
                continue;
            }

            $amountsByOffset[$offset] = (int) $row->getAttribute('day_revenue');
        }

        return $amountsByOffset;
    }

    /**
     * @return literal-string
     */
    private static function totalMinorExpression(): string
    {
        return "COALESCE(CASE WHEN (purchase->>'total') ~ '^-?[0-9]+$' THEN (purchase->>'total')::bigint ELSE 0 END, 0)";
    }

    /**
     * @return literal-string
     */
    private static function paymentMethodKeyExpression(): string
    {
        return "COALESCE(payment->>'payment_type', transaction_data->>'payment_method', 'unknown')";
    }

    private function normalizePaymentMethod(mixed $method): string
    {
        $methodValue = mb_trim((string) ($method ?? 'unknown'));
        $methodLower = mb_strtolower($methodValue);

        return match ($methodLower) {
            'fpx' => 'FPX',
            'card', 'credit_card', 'debit_card' => 'Card',
            'ewallet', 'e-wallet' => 'E-Wallet',
            'bnpl', 'buy_now_pay_later' => 'BNPL',
            'bank_transfer' => 'Bank Transfer',
            default => $methodValue !== '' ? ucfirst($methodValue) : 'Unknown',
        };
    }

    private function formatPeriod(mixed $date, string $groupBy): string
    {
        $carbon = $date instanceof CarbonImmutable ? $date : CarbonImmutable::parse($date);

        return match ($groupBy) {
            'hour' => $carbon->format('Y-m-d H:00:00'),
            'day' => $carbon->format('Y-m-d'),
            'week' => $carbon->startOfWeek()->format('Y-m-d'),
            'month' => $carbon->format('Y-m-01'),
            default => $carbon->format('Y-m-d'),
        };
    }
}
