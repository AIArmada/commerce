<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionBalanceAudit;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionCurrencyTotals;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionRevenueWindow;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class ReadConversionStatistics implements ConversionStatisticsReader
{
    public function count(array $affiliateIds, int $connectionIdentity, ?DateTimeInterface $from = null, ?DateTimeInterface $until = null, ?array $statuses = null, bool $includeGlobal = true, bool $inclusiveUntil = false): int
    {
        $query = $this->query($connectionIdentity, $from, $until, $statuses, $includeGlobal, $inclusiveUntil);

        return $affiliateIds === [] ? 0 : $query->whereIn('affiliate_id', $affiliateIds)->whereNull('parent_conversion_id')->count();
    }

    /**
     * @param  list<array{from: DateTimeInterface, until: DateTimeInterface}>  $windows
     * @param  list<string>  $statuses
     * @return array<string, int> Number of qualifying windows per affiliate.
     */
    public function qualifyingWindowCounts(array $windows, int $minimumCount, int $connectionIdentity, array $statuses, bool $includeGlobal): array
    {
        $qualifying = [];

        foreach (array_chunk($windows, 100) as $chunk) {
            foreach ($chunk as $index => $window) {
                $query = $this->query($connectionIdentity, $window['from'], $window['until'], $statuses, $includeGlobal, true)
                    ->whereNull('parent_conversion_id')
                    ->select('affiliate_id')
                    ->selectRaw('CAST(? AS INTEGER) AS window_index', [$index])
                    ->groupBy('affiliate_id', 'window_index')
                    ->havingRaw('COUNT(*) >= ?', [$minimumCount]);

                foreach (array_slice($chunk, 0, $index) as $prior) {
                    $query->where(static function (Builder $query) use ($prior): void {
                        $query->where('occurred_at', '<', $prior['from'])
                            ->orWhere('occurred_at', '>', $prior['until']);
                    });
                }

                foreach ($query->get() as $row) {
                    $id = (string) $row->affiliate_id;
                    $qualifying[$id] = ($qualifying[$id] ?? 0) + 1;
                }
            }
        }

        return $qualifying;
    }

    public function totals(string $affiliateId, string $fallbackCurrency, int $connectionIdentity, ?DateTimeInterface $from = null, ?DateTimeInterface $until = null, ?array $statuses = null, bool $includeGlobal = true, bool $inclusiveUntil = false): array
    {
        $rows = $this->query($connectionIdentity, $from, $until, $statuses, $includeGlobal, $inclusiveUntil)
            ->where('affiliate_id', $affiliateId)
            ->selectRaw('commission_currency AS currency, COUNT(CASE WHEN parent_conversion_id IS NULL THEN 1 END) AS conversion_count, COALESCE(SUM(value_minor), 0) AS revenue_minor, COALESCE(SUM(commission_minor), 0) AS commission_minor')
            ->groupBy('commission_currency')
            ->get();

        return $this->foldTotals($rows, $fallbackCurrency);
    }

    public function totalsForAffiliates(array $affiliateIds, string $fallbackCurrency, int $connectionIdentity, ?DateTimeInterface $from = null, ?DateTimeInterface $until = null, bool $includeGlobal = true): array
    {
        $this->assertConnection($connectionIdentity);
        $totals = [];

        foreach (array_chunk(array_values(array_unique($affiliateIds)), 500) as $ids) {
            $rows = $this->query($connectionIdentity, $from, $until, null, $includeGlobal, true)
                ->whereIn('affiliate_id', $ids)
                ->selectRaw('commission_currency AS currency, COUNT(CASE WHEN parent_conversion_id IS NULL THEN 1 END) AS conversion_count, COALESCE(SUM(value_minor), 0) AS revenue_minor, COALESCE(SUM(commission_minor), 0) AS commission_minor')
                ->groupBy('commission_currency')
                ->get();

            foreach ($this->foldTotals($rows, $fallbackCurrency) as $row) {
                $previous = $totals[$row->currency] ?? null;

                $totals[$row->currency] = new ConversionCurrencyTotals(
                    $row->currency,
                    ($previous->count ?? 0) + $row->count,
                    ($previous->revenueMinor ?? 0) + $row->revenueMinor,
                    ($previous->commissionMinor ?? 0) + $row->commissionMinor,
                );
            }
        }

        ksort($totals);

        return array_values($totals);
    }

    /**
     * @param  iterable<AffiliateConversion>  $rows
     * @return list<ConversionCurrencyTotals>
     */
    private function foldTotals(iterable $rows, string $fallbackCurrency): array
    {
        $totals = [];

        foreach ($rows as $row) {
            $currency = mb_strtoupper(mb_trim((string) $row->getAttribute('currency')));
            $currency = $currency === '' ? $fallbackCurrency : $currency;
            $previous = $totals[$currency] ?? null;

            $totals[$currency] = new ConversionCurrencyTotals(
                $currency,
                ($previous->count ?? 0) + (int) $row->getAttribute('conversion_count'),
                ($previous->revenueMinor ?? 0) + (int) $row->getAttribute('revenue_minor'),
                ($previous->commissionMinor ?? 0) + (int) $row->getAttribute('commission_minor'),
            );
        }

        ksort($totals);

        return array_values($totals);
    }

    public function revenueWindow(string $affiliateId, string $fallbackCurrency, int $connectionIdentity, DateTimeInterface $from): ConversionRevenueWindow
    {
        $rows = $this->query($connectionIdentity, null, null, null, true, false)
            ->where('affiliate_id', $affiliateId)
            ->selectRaw('commission_currency AS currency, COALESCE(SUM(value_minor), 0) AS lifetime, COALESCE(SUM(CASE WHEN occurred_at >= ? THEN COALESCE(value_minor, 0) ELSE 0 END), 0) AS personal', [$from])
            ->groupBy('commission_currency')
            ->get();

        $personal = [];
        $lifetime = [];

        foreach ($rows as $row) {
            $currency = mb_strtoupper(mb_trim((string) $row->getAttribute('currency')));
            $currency = $currency === '' ? $fallbackCurrency : $currency;
            $personal[$currency] = ($personal[$currency] ?? 0) + (int) $row->getAttribute('personal');
            $lifetime[$currency] = ($lifetime[$currency] ?? 0) + (int) $row->getAttribute('lifetime');
        }

        return new ConversionRevenueWindow($personal, $lifetime);
    }

    public function balanceAudit(string $affiliateId, string $currency, int $connectionIdentity): ConversionBalanceAudit
    {
        $rows = $this->query($connectionIdentity, null, null, null, true, false)
            ->where('affiliate_id', $affiliateId)
            ->whereRaw('UPPER(commission_currency) = ?', [mb_strtoupper($currency)])
            ->where(static function (Builder $query): void {
                $query->where('status', ApprovedConversion::value())
                    ->orWhere(static fn (Builder $query): Builder => $query->where('status', PaidConversion::value())->whereNotNull('affiliate_payout_id'))
                    ->orWhere(static fn (Builder $query): Builder => $query->where('status', ReversedConversion::value())->whereNull('affiliate_payout_id')->whereNotNull('paid_at'));
            })
            ->selectRaw('status AS status_value, affiliate_payout_id, COALESCE(SUM(commission_minor), 0) AS total')
            ->groupBy('status', 'affiliate_payout_id')
            ->get();

        $approved = 0;
        $clawbacks = 0;
        $paid = [];

        foreach ($rows as $row) {
            $amount = (int) $row->getAttribute('total');

            if ($row->getAttribute('status_value') === ApprovedConversion::value()) {
                $approved += $amount;
            } elseif ($row->getAttribute('status_value') === ReversedConversion::value()) {
                $clawbacks += $amount;
            } elseif ($row->affiliate_payout_id !== null) {
                $paid[(string) $row->affiliate_payout_id] = $amount;
            }
        }

        return new ConversionBalanceAudit($approved, $clawbacks, $paid);
    }

    public function assertConnection(int $connectionIdentity): void
    {
        if (spl_object_id((new AffiliateConversion)->getConnection()) !== $connectionIdentity) {
            throw new LogicException('Conversion statistics require a shared database connection.');
        }
    }

    /**
     * @param  list<string>|null  $statuses
     * @return Builder<AffiliateConversion>
     */
    private function query(int $connectionIdentity, ?DateTimeInterface $from, ?DateTimeInterface $until, ?array $statuses, bool $includeGlobal, bool $inclusiveUntil): Builder
    {
        $this->assertConnection($connectionIdentity);
        $query = AffiliateConversion::query()->forOwner(includeGlobal: $includeGlobal);

        if ($statuses !== null) {
            $query->whereIn('status', $statuses);
        }

        if ($from !== null) {
            $query->where('occurred_at', '>=', $from);
        }

        if ($until !== null) {
            $query->where('occurred_at', $inclusiveUntil ? '<=' : '<', $until);
        }

        return $query;
    }
}
