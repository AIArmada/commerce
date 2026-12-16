<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use DateTimeInterface;

interface ConversionStatisticsReader
{
    public function revenueWindow(string $affiliateId, string $fallbackCurrency, int $connectionIdentity, DateTimeInterface $from, DateTimeInterface $until, bool $includeLifetime = true): ConversionRevenueWindow;

    public function balanceAudit(string $affiliateId, string $currency, string $payerReference, int $connectionIdentity): ConversionBalanceAudit;

    public function assertConnection(int $connectionIdentity): void;

    /**
     * @param  list<string>  $affiliateIds
     * @return list<ConversionCurrencyTotals>
     */
    public function totalsForAffiliates(array $affiliateIds, string $fallbackCurrency, int $connectionIdentity, ?DateTimeInterface $from = null, ?DateTimeInterface $until = null, bool $includeGlobal = true): array;

    /**
     * @param  list<string>  $affiliateIds
     * @param  list<string>|null  $statuses
     */
    public function count(array $affiliateIds, int $connectionIdentity, ?DateTimeInterface $from = null, ?DateTimeInterface $until = null, ?array $statuses = null, bool $includeGlobal = true, bool $inclusiveUntil = false): int;

    /**
     * @param  list<array{from: DateTimeInterface, until: DateTimeInterface}>  $windows
     * @param  list<string>  $statuses
     * @return array<string, int> Number of qualifying windows per affiliate.
     */
    public function qualifyingWindowCounts(array $windows, int $minimumCount, int $connectionIdentity, array $statuses, bool $includeGlobal): array;

    /**
     * @param  list<string>|null  $statuses
     * @return list<ConversionCurrencyTotals>
     */
    public function totals(string $affiliateId, string $fallbackCurrency, int $connectionIdentity, ?DateTimeInterface $from = null, ?DateTimeInterface $until = null, ?array $statuses = null, bool $includeGlobal = true, bool $inclusiveUntil = false, bool $explicitGlobal = false): array;
}
