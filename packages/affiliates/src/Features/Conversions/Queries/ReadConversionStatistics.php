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
use AIArmada\Affiliates\Support\RevenueVolume;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use LogicException;
use stdClass;

final readonly class ReadConversionStatistics implements ConversionStatisticsReader
{
    private const string DIRECT_COMMERCIAL_SQL = "parent_conversion_id IS NULL AND COALESCE(channel, '') <> 'upline' AND COALESCE(conversion_type, '') NOT IN ('reward_award', 'performance_bonus') AND performance_bonus_key IS NULL";

    /** @var list<string> */
    private const array DEFAULT_STATUSES = [
        'pending',
        'qualified',
        'approved',
        'paid',
    ];

    public function count(array $affiliateIds, int $connectionIdentity, ?DateTimeInterface $from = null, ?DateTimeInterface $until = null, ?array $statuses = null, bool $includeGlobal = true, bool $inclusiveUntil = false): int
    {
        $query = $this->query($connectionIdentity, $from, $until, $statuses, $includeGlobal, $inclusiveUntil);

        return $affiliateIds === [] ? 0 : $query->whereIn('affiliate_id', $affiliateIds)->whereRaw(self::DIRECT_COMMERCIAL_SQL)->count();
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
            $cases = [];
            $bindings = [];

            foreach ($chunk as $index => $window) {
                $cases[] = 'WHEN occurred_at >= ? AND occurred_at <= ? THEN CAST(? AS INTEGER)';
                $bindings[] = $window['from'];
                $bindings[] = $window['until'];
                $bindings[] = $index;
            }

            $rows = $this->query($connectionIdentity, $chunk[0]['from'], $chunk[array_key_last($chunk)]['until'], $statuses, $includeGlobal, true, explicitGlobal: true)
                ->whereRaw(self::DIRECT_COMMERCIAL_SQL)
                ->toBase()
                ->select('affiliate_id')
                ->selectRaw('CASE ' . implode(' ', $cases) . ' END AS window_index', $bindings)
                ->groupBy('affiliate_id', 'window_index')
                ->havingRaw('COUNT(*) >= ?', [$minimumCount])
                ->get();

            foreach ($rows as $row) {
                if ($row->window_index === null) {
                    continue;
                }

                $id = (string) $row->affiliate_id;
                $qualifying[$id] = ($qualifying[$id] ?? 0) + 1;
            }
        }

        return $qualifying;
    }

    public function totals(string $affiliateId, string $fallbackCurrency, int $connectionIdentity, ?DateTimeInterface $from = null, ?DateTimeInterface $until = null, ?array $statuses = null, bool $includeGlobal = true, bool $inclusiveUntil = false, bool $explicitGlobal = false): array
    {
        $statuses ??= self::DEFAULT_STATUSES;
        $rows = $this->query($connectionIdentity, $from, $until, $statuses, $includeGlobal, $inclusiveUntil, $explicitGlobal)
            ->where('affiliate_id', $affiliateId)
            ->toBase()
            ->selectRaw('commission_currency AS currency, COUNT(CASE WHEN ' . self::DIRECT_COMMERCIAL_SQL . ' THEN 1 END) AS conversion_count, COALESCE(SUM(value_minor), 0) AS revenue_minor, COALESCE(SUM(commission_minor), 0) AS commission_minor')
            ->groupBy('commission_currency')
            ->get();

        return $this->foldTotals($rows, $fallbackCurrency);
    }

    public function totalsForAffiliates(array $affiliateIds, string $fallbackCurrency, int $connectionIdentity, ?DateTimeInterface $from = null, ?DateTimeInterface $until = null, bool $includeGlobal = true): array
    {
        $this->assertConnection($connectionIdentity);
        $statuses = self::DEFAULT_STATUSES;
        $totals = [];

        foreach (array_chunk(array_values(array_unique($affiliateIds)), 500) as $ids) {
            $rows = $this->query($connectionIdentity, $from, $until, $statuses, $includeGlobal, true)
                ->whereIn('affiliate_id', $ids)
                ->toBase()
                ->selectRaw('commission_currency AS currency, COUNT(CASE WHEN ' . self::DIRECT_COMMERCIAL_SQL . ' THEN 1 END) AS conversion_count, COALESCE(SUM(value_minor), 0) AS revenue_minor, COALESCE(SUM(commission_minor), 0) AS commission_minor')
                ->groupBy('commission_currency')
                ->get();

            foreach ($this->foldTotals($rows, $fallbackCurrency) as $row) {
                $previous = $totals[$row->currency] ?? null;

                $totals[$row->currency] = new ConversionCurrencyTotals(
                    $row->currency,
                    ($previous->count ?? 0) + $row->count,
                    RevenueVolume::addMinor($previous->revenueMinor ?? 0, $row->revenueMinor),
                    RevenueVolume::addMinor($previous->commissionMinor ?? 0, $row->commissionMinor),
                );
            }
        }

        ksort($totals);

        return array_values($totals);
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @return list<ConversionCurrencyTotals>
     */
    private function foldTotals(Collection $rows, string $fallbackCurrency): array
    {
        $totals = [];

        foreach ($rows as $row) {
            $currency = mb_strtoupper(mb_trim((string) $row->currency));
            $currency = $currency === '' ? $fallbackCurrency : $currency;
            $previous = $totals[$currency] ?? null;

            $totals[$currency] = new ConversionCurrencyTotals(
                $currency,
                ($previous->count ?? 0) + (int) $row->conversion_count,
                RevenueVolume::addMinor($previous->revenueMinor ?? 0, $row->revenue_minor),
                RevenueVolume::addMinor($previous->commissionMinor ?? 0, $row->commission_minor),
            );
        }

        ksort($totals);

        return array_values($totals);
    }

    public function revenueWindow(string $affiliateId, string $fallbackCurrency, int $connectionIdentity, DateTimeInterface $from, DateTimeInterface $until, bool $includeLifetime = true): ConversionRevenueWindow
    {
        $rows = $this->query($connectionIdentity, $includeLifetime ? null : $from, $until, self::DEFAULT_STATUSES, true, true)
            ->where('affiliate_id', $affiliateId)
            ->toBase()
            ->selectRaw('commission_currency AS currency, COALESCE(SUM(CASE WHEN occurred_at >= ? THEN COALESCE(value_minor, 0) ELSE 0 END), 0) AS personal', [$from])
            ->selectRaw($includeLifetime ? 'COALESCE(SUM(value_minor), 0) AS lifetime' : '0 AS lifetime')
            ->groupBy('commission_currency')
            ->get();

        $personal = [];
        $lifetime = [];

        foreach ($rows as $row) {
            $currency = mb_strtoupper(mb_trim((string) $row->currency));
            $currency = $currency === '' ? $fallbackCurrency : $currency;
            $personal[$currency] = RevenueVolume::addMinor($personal[$currency] ?? 0, $row->personal);
            if ($includeLifetime) {
                $lifetime[$currency] = RevenueVolume::addMinor($lifetime[$currency] ?? 0, $row->lifetime);
            }
        }

        return new ConversionRevenueWindow($personal, $lifetime);
    }

    public function balanceAudit(string $affiliateId, string $currency, string $payerReference, int $connectionIdentity): ConversionBalanceAudit
    {
        $rows = $this->query($connectionIdentity, null, null, null, true, false)
            ->where('affiliate_id', $affiliateId)
            ->where('payer_reference', $payerReference)
            ->whereRaw('UPPER(commission_currency) = ?', [mb_strtoupper($currency)])
            ->where(static function (Builder $query): void {
                $query->where('status', ApprovedConversion::value())
                    ->orWhere(static fn (Builder $query): Builder => $query->where('status', PaidConversion::value())->whereNotNull('affiliate_payout_id'))
                    ->orWhere(static fn (Builder $query): Builder => $query->where('status', ReversedConversion::value())->whereNull('affiliate_payout_id')->whereNotNull('paid_at'));
            })
            ->toBase()
            ->selectRaw('status, affiliate_payout_id, COALESCE(SUM(commission_minor), 0) AS total')
            ->groupBy('status', 'affiliate_payout_id')
            ->get();

        $approved = 0;
        $clawbacks = 0;
        $paid = [];

        foreach ($rows as $row) {
            $amount = RevenueVolume::addMinor(0, $row->total);

            if ($row->status === ApprovedConversion::value()) {
                $approved = RevenueVolume::addMinor($approved, $amount);
            } elseif ($row->status === ReversedConversion::value()) {
                $clawbacks = RevenueVolume::addMinor($clawbacks, $amount);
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
    private function query(int $connectionIdentity, ?DateTimeInterface $from, ?DateTimeInterface $until, ?array $statuses, bool $includeGlobal, bool $inclusiveUntil, bool $explicitGlobal = false): Builder
    {
        $this->assertConnection($connectionIdentity);
        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');
        $query = AffiliateConversion::query();

        if ($explicitGlobal && $config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
            $query = OwnerQuery::applyToEloquentBuilder($query->withoutOwnerScope(), $owner, $includeGlobal);
        } else {
            $query->forOwner(includeGlobal: $includeGlobal);
        }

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
