<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Reporting\Actions;

use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionReportingReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReportingReader;
use AIArmada\Affiliates\Features\Reporting\Api\DailyStatRecord;
use AIArmada\Affiliates\Features\Reporting\Api\DailyStatsWriter;
use AIArmada\Affiliates\Features\Reporting\Models\AffiliateDailyStat;
use AIArmada\Affiliates\Support\RevenueVolume;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use LogicException;

final readonly class AggregateDailyStats implements DailyStatsWriter
{
    private const int CHUNK_SIZE = 500;

    private const int UPSERT_CHUNK_SIZE = 500;

    public function __construct(private DeleteAffiliateDailyStats $delete, private AttributionReportingReader $attributions, private ConversionStatisticsReader $conversions) {}

    /**
     * Aggregate statistics for all affiliates on a given date.
     */
    public function aggregate(CarbonImmutable $date): int
    {
        $connection = (new AffiliateDailyStat)->getConnection();
        $affiliateCount = 0;
        $chunk = [];

        foreach (app(AffiliateReportingReader::class)->scopedIds(spl_object_id($connection)) as $id) {
            $chunk[] = (string) $id;

            if (count($chunk) === self::CHUNK_SIZE) {
                $affiliateCount += $this->persistChunkTransaction($chunk, $date, $connection);
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            $affiliateCount += $this->persistChunkTransaction($chunk, $date, $connection);
        }

        return $affiliateCount;
    }

    /**
     * Aggregate statistics for a specific affiliate on a date.
     *
     * One row per active currency. Click-level counts live on the affiliate
     * currency row only so period sums never double-count; conversion counts
     * and money are per leg and sum cleanly.
     *
     * @return list<DailyStatRecord>
     */
    public function aggregateForAffiliate(string $affiliateId, CarbonImmutable $date): array
    {
        if (! Str::isUuid($affiliateId)) {
            throw new ModelNotFoundException('Affiliate not found.');
        }

        $connection = (new AffiliateDailyStat)->getConnection();

        return $connection->transaction(function () use ($affiliateId, $date, $connection): array {
            $this->persistChunk([$affiliateId], $date, $connection, true);

            return array_values(AffiliateDailyStat::query()
                ->where('affiliate_id', $affiliateId)
                ->where('date', $date->toDateString())
                ->orderBy('currency')
                ->get()->map(static fn (AffiliateDailyStat $stat): DailyStatRecord => new DailyStatRecord(
                    (string) $stat->getKey(),
                    $stat->currency,
                    $stat->clicks,
                    $stat->unique_clicks,
                    $stat->attributions,
                    $stat->conversions,
                    $stat->revenue_cents,
                    $stat->commission_cents,
                ))->all());
        }, attempts: 3);
    }

    /**
     * Recalculate derived statistics for a requested date range.
     */
    public function aggregateRange(CarbonImmutable $startDate, CarbonImmutable $endDate): int
    {
        $totalProcessed = 0;
        $currentDate = $startDate;

        while ($currentDate->lte($endDate)) {
            $totalProcessed += $this->aggregate($currentDate);
            $currentDate = $currentDate->addDay();
        }

        return $totalProcessed;
    }

    public function deleteForAffiliate(string $affiliateId): void
    {
        $this->delete->execute($affiliateId);
    }

    /** @param list<string> $affiliateIds */
    private function persistChunkTransaction(array $affiliateIds, CarbonImmutable $date, Connection $connection): int
    {
        $connection->transaction(function () use ($affiliateIds, $date, $connection): void {
            $this->persistChunk($affiliateIds, $date, $connection, true);
        }, attempts: 3);

        return count($affiliateIds);
    }

    /** @param list<string> $affiliateIds */
    private function persistChunk(array $affiliateIds, CarbonImmutable $date, Connection $connection, bool $lockAffiliates): void
    {
        $connectionIdentity = spl_object_id($connection);
        $this->attributions->assertSharedConnection($connectionIdentity);
        $this->conversions->assertConnection($connectionIdentity);

        $affiliates = $this->affiliates($affiliateIds, $connection, $lockAffiliates);
        $dayStart = $date->startOfDay();
        $dayEnd = $date->endOfDay();
        $dayEndExclusive = $dayStart->addDay();

        $touchpointStats = $this->touchpointStats($affiliateIds, $dayStart, $dayEnd, $connection);
        $breakdowns = $this->touchpointBreakdowns($affiliateIds, $dayStart, $dayEnd, $connection);
        $attributions = $this->attributionCounts($affiliateIds, $dayStart, $dayEnd, $connection);
        $legsByAffiliate = $this->conversionLegs($affiliateIds, $affiliates, $dayStart, $dayEndExclusive, $connection);

        $existingRows = AffiliateDailyStat::query()
            ->whereIn('affiliate_id', $affiliateIds)
            ->where('date', $date->toDateString())
            ->get(['id', 'affiliate_id', 'currency']);

        $now = CarbonImmutable::now();
        $upsertRows = [];

        foreach ($affiliateIds as $affiliateId) {
            $affiliate = $affiliates[$affiliateId];
            $reference = $this->referenceCurrency($affiliate['currency']);
            $stats = $touchpointStats[$affiliateId] ?? ['clicks' => 0, 'unique_clicks' => 0];
            $clicks = $stats['clicks'];
            $uniqueClicks = $stats['unique_clicks'];
            $attributionCount = $attributions[$affiliateId] ?? 0;
            $legs = $legsByAffiliate[$affiliateId] ?? [];
            ksort($legs);

            if ($legs === [] || (($clicks > 0 || $attributionCount > 0) && ! isset($legs[$reference]))) {
                $legs[$reference] = ['conversions' => 0, 'revenue' => 0, 'commission' => 0];
            }

            $legsByAffiliate[$affiliateId] = $legs;
            $totalConversions = array_sum(array_column($legs, 'conversions'));
            $conversionRate = $clicks > 0 ? $totalConversions / $clicks : 0;
            $breakdown = json_encode($breakdowns[$affiliateId] ?? ['by_source' => [], 'by_campaign' => []], JSON_THROW_ON_ERROR);

            foreach ($legs as $currency => $leg) {
                $primary = $currency === $reference;

                $upsertRows[] = [
                    'id' => (string) Str::uuid(),
                    'affiliate_id' => $affiliateId,
                    'date' => $date->toDateString(),
                    'currency' => $currency,
                    'owner_type' => $affiliate['owner_type'],
                    'owner_id' => $affiliate['owner_id'],
                    'clicks' => $primary ? $clicks : 0,
                    'unique_clicks' => $primary ? $uniqueClicks : 0,
                    'attributions' => $primary ? $attributionCount : 0,
                    'conversions' => $leg['conversions'],
                    'revenue_cents' => $leg['revenue'],
                    'commission_cents' => $leg['commission'],
                    'refunds' => 0,
                    'refund_amount_cents' => 0,
                    'conversion_rate' => $primary ? $conversionRate : 0,
                    'epc_cents' => $clicks > 0 ? $leg['commission'] / $clicks : 0,
                    'breakdown' => $primary ? $breakdown : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($upsertRows, self::UPSERT_CHUNK_SIZE) as $rows) {
            AffiliateDailyStat::upsert(
                $rows,
                ['affiliate_id', 'date', 'currency'],
                ['owner_type', 'owner_id', 'clicks', 'unique_clicks', 'attributions', 'conversions', 'revenue_cents', 'commission_cents', 'conversion_rate', 'epc_cents', 'breakdown', 'updated_at'],
            );
        }

        $staleIds = [];

        foreach ($existingRows as $row) {
            $currencies = array_map(static fn (string $currency): string => $currency, array_keys($legsByAffiliate[(string) $row->affiliate_id] ?? []));

            if (! in_array((string) $row->currency, $currencies, true)) {
                $staleIds[] = (string) $row->getKey();
            }
        }

        foreach (array_chunk($staleIds, self::UPSERT_CHUNK_SIZE) as $batch) {
            AffiliateDailyStat::query()->whereKey($batch)->delete();
        }
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return array<string, array{currency: string|null, owner_type: string|null, owner_id: string|null}>
     */
    private function affiliates(array $affiliateIds, Connection $connection, bool $lock): array
    {
        $ownerTable = app(MerchantIdentity::class)->ownerTable();

        if ($ownerTable->connectionIdentity !== spl_object_id($connection)) {
            throw new LogicException('Daily stats aggregation requires a shared database connection.');
        }

        $key = $ownerTable->keyColumn;
        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');
        $query = $connection->table($ownerTable->table)
            ->whereIn($key, $affiliateIds)
            ->select([$key, 'currency', $config->ownerTypeColumn, $config->ownerIdColumn]);

        $this->applyOwnerScope($query, $ownerTable->table, false);

        if ($lock) {
            $query->orderBy($key)->lockForUpdate();
        }

        $affiliates = [];

        foreach ($query->get() as $row) {
            $id = (string) $row->{$key};
            $ownerType = $row->{$config->ownerTypeColumn} ?? null;
            $ownerId = $row->{$config->ownerIdColumn} ?? null;

            $affiliates[$id] = [
                'currency' => is_string($row->currency) ? $row->currency : null,
                'owner_type' => is_string($ownerType) && $ownerType !== '' ? $ownerType : null,
                'owner_id' => $ownerId === null ? null : (string) $ownerId,
            ];
        }

        foreach ($affiliateIds as $affiliateId) {
            if (! isset($affiliates[$affiliateId])) {
                throw new ModelNotFoundException('Affiliate not found.');
            }
        }

        return $affiliates;
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return array<string, array{clicks: int, unique_clicks: int}>
     */
    private function touchpointStats(array $affiliateIds, CarbonImmutable $start, CarbonImmutable $end, Connection $connection): array
    {
        $table = (string) config('affiliates.database.tables.touchpoints', 'affiliate_touchpoints');
        $query = $connection->table($table)
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereBetween('touched_at', [$start, $end])
            ->select('affiliate_id')
            ->selectRaw('COUNT(*) as clicks, COUNT(DISTINCT ip_address) as unique_clicks')
            ->groupBy('affiliate_id');

        $this->applyOwnerScope($query, $table, false);
        $stats = [];

        foreach ($query->get() as $row) {
            $stats[(string) $row->affiliate_id] = [
                'clicks' => (int) ($row->clicks ?? 0),
                'unique_clicks' => (int) ($row->unique_clicks ?? 0),
            ];
        }

        return $stats;
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return array<string, array{by_source: array<string, int>, by_campaign: array<string, int>}>
     */
    private function touchpointBreakdowns(array $affiliateIds, CarbonImmutable $start, CarbonImmutable $end, Connection $connection): array
    {
        $table = (string) config('affiliates.database.tables.touchpoints', 'affiliate_touchpoints');
        $query = $connection->table($table)
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereBetween('touched_at', [$start, $end])
            ->select('affiliate_id', 'source', 'campaign')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('affiliate_id', 'source', 'campaign');

        $this->applyOwnerScope($query, $table, false);
        $breakdowns = [];

        foreach ($affiliateIds as $affiliateId) {
            $breakdowns[$affiliateId] = ['by_source' => [], 'by_campaign' => []];
        }

        foreach ($query->get() as $row) {
            $affiliateId = (string) $row->affiliate_id;
            $breakdowns[$affiliateId] ??= ['by_source' => [], 'by_campaign' => []];
            $count = (int) ($row->count ?? 0);

            if (is_string($row->source)) {
                $breakdowns[$affiliateId]['by_source'][$row->source] = ($breakdowns[$affiliateId]['by_source'][$row->source] ?? 0) + $count;
            }

            if (is_string($row->campaign)) {
                $breakdowns[$affiliateId]['by_campaign'][$row->campaign] = ($breakdowns[$affiliateId]['by_campaign'][$row->campaign] ?? 0) + $count;
            }
        }

        return $breakdowns;
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return array<string, int>
     */
    private function attributionCounts(array $affiliateIds, CarbonImmutable $start, CarbonImmutable $end, Connection $connection): array
    {
        $table = (string) config('affiliates.database.tables.attributions', 'affiliate_attributions');
        $query = $connection->table($table)
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereBetween('first_seen_at', [$start, $end])
            ->select('affiliate_id')
            ->selectRaw('COUNT(*) as attributions')
            ->groupBy('affiliate_id');

        $this->applyOwnerScope($query, $table, false);
        $counts = [];

        foreach ($query->get() as $row) {
            $counts[(string) $row->affiliate_id] = (int) ($row->attributions ?? 0);
        }

        return $counts;
    }

    /**
     * @param  list<string>  $affiliateIds
     * @param  array<string, array{currency: string|null, owner_type: string|null, owner_id: string|null}>  $affiliates
     * @return array<string, array<string, array{conversions: int, revenue: int, commission: int}>>
     */
    private function conversionLegs(array $affiliateIds, array $affiliates, CarbonImmutable $start, CarbonImmutable $endExclusive, Connection $connection): array
    {
        $table = (string) config('affiliates.database.tables.conversions', 'affiliate_conversions');
        $query = $connection->table($table)
            ->whereIn('affiliate_id', $affiliateIds)
            ->where('occurred_at', '>=', $start)
            ->where('occurred_at', '<', $endExclusive)
            ->select('affiliate_id', 'commission_currency as currency')
            ->selectRaw('COUNT(CASE WHEN parent_conversion_id IS NULL THEN 1 END) as conversion_count, COALESCE(SUM(value_minor), 0) as revenue_minor, COALESCE(SUM(commission_minor), 0) as commission_minor')
            ->groupBy('affiliate_id', 'commission_currency');

        $this->applyOwnerScope($query, $table, true);
        $legs = [];

        foreach ($query->get() as $row) {
            $affiliateId = (string) $row->affiliate_id;
            $fallback = $this->referenceCurrency($affiliates[$affiliateId]['currency'] ?? null);
            $currency = is_string($row->currency) && mb_trim($row->currency) !== ''
                ? mb_strtoupper(mb_trim($row->currency))
                : $fallback;
            $previous = $legs[$affiliateId][$currency] ?? ['conversions' => 0, 'revenue' => 0, 'commission' => 0];

            $legs[$affiliateId][$currency] = [
                'conversions' => $previous['conversions'] + (int) ($row->conversion_count ?? 0),
                'revenue' => RevenueVolume::addMinor($previous['revenue'], $row->revenue_minor),
                'commission' => RevenueVolume::addMinor($previous['commission'], $row->commission_minor),
            ];
        }

        return $legs;
    }

    private function applyOwnerScope(QueryBuilder $query, string $table, bool $includeGlobal): void
    {
        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');

        if (! $config->enabled) {
            return;
        }

        $owner = OwnerContext::resolveConfigured($config);
        OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Daily stats aggregation requires an owner context or explicit global context.');

        OwnerQuery::applyToQueryBuilder(
            $query,
            $owner,
            $includeGlobal && $config->includeGlobal,
            "{$table}.{$config->ownerTypeColumn}",
            "{$table}.{$config->ownerIdColumn}",
        );
    }

    private function referenceCurrency(?string $currency): string
    {
        if (is_string($currency) && mb_trim($currency) !== '') {
            return mb_strtoupper(mb_trim($currency));
        }

        return mb_strtoupper((string) config('affiliates.currency.default', 'MYR'));
    }
}
