<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Queries;

use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\ConversionStatus;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReportingReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateBonusCandidate;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateBonusReader;
use AIArmada\Affiliates\Support\BonusConfig;
use AIArmada\Affiliates\Support\RevenueVolume;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class CalculatePerformanceBonuses implements PerformanceBonusCalculation
{
    public function __construct(private ConversionStatisticsReader $statistics, private ConversionReportingReader $reporting) {}

    /**
     * Calculate one configured performance bonus commission rule type.
     *
     * @return list<array{bonus_type: string, affiliate_id: string, affiliate_name: string, amount_minor: int, currency: string, reason: string, metrics: array<string, mixed>}>
     */
    public function calculatePerformanceBonuses(
        string $type,
        CarbonImmutable $from,
        CarbonImmutable $to,
        bool $includeGlobal = false,
    ): array {
        $type = CommissionRuleType::from($type);

        if ($from->greaterThan($to)) {
            throw new InvalidArgumentException('Performance bonus start must not exceed the end.');
        }

        if (! $type->isPerformanceBonus()) {
            throw new InvalidArgumentException(sprintf(
                'Commission rule type [%s] is not a performance bonus.',
                $type->value,
            ));
        }

        $observedAt = CarbonImmutable::now();

        if ($from->greaterThan($observedAt)) {
            throw new FinancialValuationUnavailable('Future bonus periods cannot be observed.');
        }

        $to = $to->min($observedAt);
        $bonuses = match ($type) {
            CommissionRuleType::TopPerformer => $this->calculateTopPerformerBonuses($from, $to, $includeGlobal),
            CommissionRuleType::Recruitment => $this->calculateRecruitmentBonuses($from, $to, $includeGlobal),
            CommissionRuleType::Consistency => $this->calculateConsistencyBonuses($from, $to, $includeGlobal),
            CommissionRuleType::Growth => $this->calculateGrowthBonuses($from, $to, $includeGlobal),
            default => [],
        };

        if ($bonuses === []) {
            return [];
        }

        $currencies = app(AffiliateBonusReader::class)->currencies(array_values(array_unique(array_column($bonuses, 'affiliate_id'))), $includeGlobal);
        $ownerConfig = OwnerScopeConfigFactory::fromConfig('affiliates.owner');
        $crossScopePreview = $includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal()
            && $ownerConfig->enabled && OwnerContext::resolveConfigured($ownerConfig) !== null;

        foreach ($bonuses as &$bonus) {
            if (! array_key_exists($bonus['affiliate_id'], $currencies)) {
                throw new FinancialValuationUnavailable('Bonus recipient currency is unavailable.');
            }

            $bonus['currency'] = MoneyFormatter::normalizeCurrency($currencies[$bonus['affiliate_id']] ?? RevenueVolume::default());
            $bonus['metrics']['observed_from'] = $from->format('Y-m-d\TH:i:s.uP');
            $bonus['metrics']['observed_until'] = $to->format('Y-m-d\TH:i:s.uP');

            if ($crossScopePreview) {
                $bonus['metrics']['cross_scope_preview'] = true;
            }
        }

        unset($bonus);

        return $bonuses;
    }

    /**
     * @return list<array{bonus_type: string, affiliate_id: string, affiliate_name: string, amount_minor: int, reason: string, metrics: array<string, mixed>}>
     */
    private function calculateTopPerformerBonuses(
        CarbonImmutable $from,
        CarbonImmutable $to,
        bool $includeGlobal,
    ): array {
        $type = CommissionRuleType::TopPerformer;
        $config = BonusConfig::topPerformer();

        if (! (bool) ($config['enabled'] ?? true)) {
            return [];
        }

        $bonuses = [];
        $thresholdCurrency = mb_strtoupper((string) ($config['min_revenue_currency'] ?? config('affiliates.currency.default', 'MYR')));

        foreach ($this->performanceLeaderboard($from, $to, 3, $includeGlobal) as $entry) {
            $revenue = RevenueVolume::measurableIn($entry['revenue_by_currency'], $thresholdCurrency, $to);

            if ($revenue < ($config['min_revenue'] ?? 100000)) {
                continue;
            }

            $position = $entry['rank'];
            $bonusAmount = $config['positions'][$position] ?? 0;

            if ($bonusAmount <= 0) {
                continue;
            }

            $bonuses[] = [
                'bonus_type' => $type->value,
                'affiliate_id' => $entry['affiliate_id'],
                'affiliate_name' => $entry['affiliate_name'],
                'amount_minor' => (int) $bonusAmount,
                'reason' => "Top Performer Bonus - #{$position} for " . $from->format('F Y'),
                'metrics' => [
                    'position' => $position,
                    'total_revenue' => $entry['total_revenue'],
                    'total_conversions' => $entry['total_conversions'],
                    'period' => $from->format('Y-m'),
                ],
            ];
        }

        return $bonuses;
    }

    /**
     * @return list<array{bonus_type: string, affiliate_id: string, affiliate_name: string, amount_minor: int, reason: string, metrics: array<string, mixed>}>
     */
    private function calculateRecruitmentBonuses(
        CarbonImmutable $from,
        CarbonImmutable $to,
        bool $includeGlobal,
    ): array {
        $type = CommissionRuleType::Recruitment;
        $config = BonusConfig::recruitment();

        if (! (bool) ($config['enabled'] ?? true)) {
            return [];
        }

        $minimumRecruits = (int) ($config['min_recruits'] ?? 3);

        $recruiters = app(AffiliateBonusReader::class)->recruiters($from, $to, $minimumRecruits, $includeGlobal);

        $bonuses = [];

        foreach ($recruiters as $recruiter) {
            $recruitCount = (int) $recruiter->recruitCount;
            $bonusAmount = min(
                $recruitCount * ($config['bonus_per_recruit'] ?? 2500),
                $config['max_bonus'] ?? 25000,
            );

            $bonuses[] = [
                'bonus_type' => $type->value,
                'affiliate_id' => $recruiter->id,
                'affiliate_name' => $recruiter->name,
                'amount_minor' => (int) $bonusAmount,
                'reason' => "Recruitment Bonus - {$recruitCount} new active recruits in " . $from->format('F Y'),
                'metrics' => [
                    'recruit_count' => $recruitCount,
                    'period' => $from->format('Y-m'),
                ],
            ];
        }

        return $bonuses;
    }

    /**
     * @return list<array{bonus_type: string, affiliate_id: string, affiliate_name: string, amount_minor: int, reason: string, metrics: array<string, mixed>}>
     */
    private function calculateConsistencyBonuses(
        CarbonImmutable $from,
        CarbonImmutable $to,
        bool $includeGlobal,
    ): array {
        $type = CommissionRuleType::Consistency;
        $config = BonusConfig::consistency();

        if (! (bool) ($config['enabled'] ?? true)) {
            return [];
        }

        $bonuses = [];
        $minWeeks = $config['min_weeks'] ?? 4;
        $minConversionsPerWeek = $config['min_conversions_per_week'] ?? 1;

        $windows = [];
        $currentWeek = $from->startOfWeek();

        while ($currentWeek->lte($to)) {
            $windows[] = [
                'from' => max($currentWeek, $from),
                'until' => min($currentWeek->endOfWeek(), $to),
            ];
            $currentWeek = $currentWeek->addWeek();
        }

        $qualifying = $minConversionsPerWeek > 0
            ? $this->statistics->qualifyingWindowCounts(
                $windows,
                (int) $minConversionsPerWeek,
                app(MerchantIdentity::class)->ownerTable()->connectionIdentity,
                [ConversionStatus::Approved->value],
                $includeGlobal,
            )
            : [];

        foreach (app(AffiliateBonusReader::class)->candidates($includeGlobal) as $affiliate) {
            $weeksWithSales = $minConversionsPerWeek > 0 ? ($qualifying[$affiliate->id] ?? 0) : count($windows);

            if ($weeksWithSales < $minWeeks) {
                continue;
            }

            $bonuses[] = [
                'bonus_type' => $type->value,
                'affiliate_id' => $affiliate->id,
                'affiliate_name' => $affiliate->name,
                'amount_minor' => (int) ($config['bonus_amount'] ?? 5000),
                'reason' => "Consistency Bonus - Sales in {$weeksWithSales} qualifying weeks",
                'metrics' => [
                    'weeks_with_sales' => $weeksWithSales,
                    'period' => $from->format('Y-m'),
                ],
            ];
        }

        return $bonuses;
    }

    /**
     * @return list<array{bonus_type: string, affiliate_id: string, affiliate_name: string, amount_minor: int, reason: string, metrics: array<string, mixed>}>
     */
    private function calculateGrowthBonuses(
        CarbonImmutable $from,
        CarbonImmutable $to,
        bool $includeGlobal,
    ): array {
        $type = CommissionRuleType::Growth;
        $config = BonusConfig::growth();

        if (! (bool) ($config['enabled'] ?? true)) {
            return [];
        }

        $minimumGrowthPercentage = (float) ($config['min_growth_percent'] ?? 25);
        $prevFrom = $from->subMonth()->startOfMonth();
        $prevTo = $from->subMonth()->endOfMonth();
        $bonuses = [];

        $affiliates = [];

        foreach (app(AffiliateBonusReader::class)->candidates($includeGlobal) as $affiliate) {
            $affiliates[] = $affiliate;
        }

        if ($affiliates === []) {
            return [];
        }

        $floorCurrency = mb_strtoupper((string) ($config['min_previous_revenue_currency'] ?? config('affiliates.currency.default', 'MYR')));
        $currentRevenues = $this->revenuesByAffiliate($affiliates, $from, $to, $includeGlobal);
        $previousRevenues = $this->revenuesByAffiliate($affiliates, $prevFrom, $prevTo, $includeGlobal);

        foreach ($affiliates as $affiliate) {
            $currentRevenue = RevenueVolume::measurableIn(
                $currentRevenues[$affiliate->id] ?? [],
                $floorCurrency,
                $to,
            );

            $previousRevenue = RevenueVolume::measurableIn(
                $previousRevenues[$affiliate->id] ?? [],
                $floorCurrency,
                $prevTo,
            );

            if ($previousRevenue <= 0 || $previousRevenue < ($config['min_previous_revenue'] ?? 50000)) {
                continue;
            }

            $growth = BigDecimal::of($currentRevenue)->minus($previousRevenue)->multipliedBy(100);
            $threshold = BigDecimal::of($previousRevenue)->multipliedBy((string) $minimumGrowthPercentage);

            if ($growth->isLessThan($threshold)) {
                continue;
            }

            $growthPercentage = $growth->dividedBy($previousRevenue, 2, RoundingMode::HalfUp)->toFloat();

            $bonuses[] = [
                'bonus_type' => $type->value,
                'affiliate_id' => $affiliate->id,
                'affiliate_name' => $affiliate->name,
                'amount_minor' => (int) ($config['bonus_amount'] ?? 10000),
                'reason' => 'Growth Bonus - ' . round($growthPercentage, 1) . '% growth vs previous month',
                'metrics' => [
                    'current_revenue' => $currentRevenue,
                    'previous_revenue' => $previousRevenue,
                    'growth_percentage' => round($growthPercentage, 2),
                    'period' => $from->format('Y-m'),
                ],
            ];
        }

        return $bonuses;
    }

    /**
     * @param  list<AffiliateBonusCandidate>  $affiliates
     * @return array<string, array<string, int>>
     */
    private function revenuesByAffiliate(array $affiliates, CarbonImmutable $from, CarbonImmutable $to, bool $includeGlobal): array
    {
        $connectionIdentity = app(MerchantIdentity::class)->ownerTable()->connectionIdentity;
        $this->statistics->assertConnection($connectionIdentity);
        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');
        $fallbacks = [];
        $ids = [];

        foreach ($affiliates as $affiliate) {
            $ids[] = $affiliate->id;
            $fallbacks[$affiliate->id] = $affiliate->currency !== null && mb_trim($affiliate->currency) !== ''
                ? mb_strtoupper(mb_trim($affiliate->currency))
                : RevenueVolume::default();
        }

        $ids = array_values(array_unique($ids));
        $result = array_fill_keys($ids, []);

        foreach (array_chunk($ids, 500) as $chunk) {
            $query = AffiliateConversion::query();

            if ($config->enabled) {
                $owner = OwnerContext::resolveConfigured($config);
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query = OwnerQuery::applyToEloquentBuilder($query->withoutOwnerScope(), $owner, $includeGlobal);
            } else {
                $query->forOwner(includeGlobal: $includeGlobal);
            }

            $rows = $query
                ->whereIn('affiliate_id', $chunk)
                ->where('status', ConversionStatus::Approved->value)
                ->where('occurred_at', '>=', $from)
                ->where('occurred_at', '<=', $to)
                ->toBase()
                ->selectRaw('affiliate_id, commission_currency AS currency, COALESCE(SUM(value_minor), 0) AS revenue_minor')
                ->groupBy('affiliate_id', 'commission_currency')
                ->get();

            foreach ($rows as $row) {
                $id = (string) $row->affiliate_id;
                $currency = mb_strtoupper(mb_trim((string) $row->currency));

                if ($currency === '') {
                    $currency = $fallbacks[$id] ?? RevenueVolume::default();
                }

                $result[$id][$currency] = RevenueVolume::addMinor($result[$id][$currency] ?? 0, $row->revenue_minor);
            }
        }

        return $result;
    }

    /**
     * Homogeneous networks rank raw sums; mixed networks require complete financial valuation.
     *
     * @return list<array{rank: int, affiliate_id: string, affiliate_name: string, total_revenue: int, total_conversions: int, revenue_currency: string, revenue_converted: bool, revenue_by_currency: array<string, int>}>
     */
    private function performanceLeaderboard(
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $limit,
        bool $includeGlobal,
    ): array {
        $default = RevenueVolume::default();
        $entries = [];

        foreach ($this->reporting->approvedCommercialByAffiliate($from, $to, $includeGlobal) as $row) {
            $id = (string) $row->affiliateId;

            $entries[$id] ??= [
                'affiliate_id' => $id,
                'affiliate_name' => (string) $row->affiliateName,
                'total_conversions' => 0,
                'by_currency' => [],
            ];

            $entries[$id]['total_conversions'] += (int) $row->conversions;

            $currency = is_string($row->currency) && mb_trim($row->currency) !== ''
                ? mb_strtoupper(mb_trim($row->currency))
                : $default;

            $entries[$id]['by_currency'][$currency] = RevenueVolume::addMinor($entries[$id]['by_currency'][$currency] ?? 0, $row->revenueMinor);
        }

        $networkCurrencies = [];

        foreach ($entries as $entry) {
            foreach (array_keys($entry['by_currency']) as $currency) {
                $networkCurrencies[$currency] = true;
            }
        }

        $homogeneous = count($networkCurrencies) === 1;

        foreach ($entries as $id => $entry) {
            if ($homogeneous) {
                $only = (string) array_key_first($entry['by_currency']);

                $entries[$id]['total_revenue'] = $entry['by_currency'][$only] ?? 0;
                $entries[$id]['revenue_currency'] = $only;
                $entries[$id]['revenue_converted'] = false;

                continue;
            }

            $converted = RevenueVolume::measurableIn($entry['by_currency'], $default, $to);

            $entries[$id]['total_revenue'] = $converted;
            $entries[$id]['revenue_currency'] = $default;
            $entries[$id]['revenue_converted'] = true;
        }

        usort($entries, function (array $left, array $right): int {
            return [$right['total_revenue'], $left['affiliate_id']] <=> [$left['total_revenue'], $right['affiliate_id']];
        });

        return array_values(collect(array_slice($entries, 0, $limit))
            ->map(fn (array $entry, int $index): array => [
                'rank' => $index + 1,
                'affiliate_id' => $entry['affiliate_id'],
                'affiliate_name' => $entry['affiliate_name'],
                'total_revenue' => $entry['total_revenue'],
                'total_conversions' => $entry['total_conversions'],
                'revenue_currency' => $entry['revenue_currency'],
                'revenue_converted' => $entry['revenue_converted'],
                'revenue_by_currency' => $entry['by_currency'],
            ])
            ->all());
    }
}
