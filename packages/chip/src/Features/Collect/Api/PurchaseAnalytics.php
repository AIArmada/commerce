<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Collect\Api;

use AIArmada\Chip\Data\DashboardMetrics;
use AIArmada\Chip\Data\RevenueMetrics;
use AIArmada\Chip\Data\TransactionMetrics;
use Carbon\CarbonImmutable;

interface PurchaseAnalytics
{
    public function getDashboardMetrics(CarbonImmutable $startDate, CarbonImmutable $endDate): DashboardMetrics;

    public function getRevenueMetrics(CarbonImmutable $startDate, CarbonImmutable $endDate): RevenueMetrics;

    public function getTransactionMetrics(CarbonImmutable $startDate, CarbonImmutable $endDate): TransactionMetrics;

    /** @return array<int, array{method: string, attempts: int, successful: int, success_rate: float, revenue: int}> */
    public function getPaymentMethodBreakdown(CarbonImmutable $startDate, CarbonImmutable $endDate): array;

    /** @return array<int, array{reason: string, count: int, lost_revenue: int}> */
    public function getFailureAnalysis(CarbonImmutable $startDate, CarbonImmutable $endDate): array;

    /** @return array<int, array{period: string, count: int, revenue: int}> */
    public function getRevenueTrend(CarbonImmutable $startDate, CarbonImmutable $endDate, string $groupBy = 'day'): array;

    public function purchaseModelClass(): string;

    public function purchaseAccessibleForCurrentOwner(string $purchaseId): bool;

    public function paymentModelClass(): string;

    public function clientModelClass(): string;

    /** @return class-string */
    public function customerLinkModelClass(): string;

    public function purchaseStatusColor(?string $status): string;

    public function purchaseStatusBadge(?string $status): string;

    public function purchasePaidAt(string $purchaseId): ?CarbonImmutable;

    /** @return array<string, string> */
    public function clientCountryOptions(): array;

    /** @return array<string, string> */
    public function paymentCurrencyOptions(): array;

    public function revenueSince(CarbonImmutable $since): int;

    public function purchaseSuccessRate(): float;

    /** @return array{active_tokens: int, token_purchases: int, token_revenue: int} */
    public function tokenStats(): array;

    /** @return array<string, array{count: int, amount: int}> */
    public function paymentMethodTotals(): array;

    /** @return array<int, int> */
    public function revenueByDayOffset(CarbonImmutable $startDate, CarbonImmutable $endDate): array;
}
