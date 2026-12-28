<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusQueries;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\Support\RevenueVolume;
use AIArmada\CommerceSupport\Support\CurrencyConverter;
use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Support\ReportingValuationPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use LogicException;

final readonly class QueryPerformanceBonuses implements PerformanceBonusQueries
{
    public function __construct(
        private PerformanceBonusCalculation $commissionRules,
    ) {}

    public function calculateBonuses(
        ?CarbonImmutable $from = null,
        ?CarbonImmutable $to = null
    ): array {
        $from ??= CarbonImmutable::now()->startOfMonth()->subMonth();
        $to ??= $from->endOfMonth();

        $bonuses = [];

        foreach (CommissionRuleType::performanceBonusCases() as $type) {
            $ruleBonuses = $this->commissionRules->calculatePerformanceBonuses($type->value, $from, $to);

            foreach ($ruleBonuses as $bonus) {
                $bonuses[$bonus['affiliate_id'] . '_' . $bonus['bonus_type']] = $bonus;
            }
        }

        return $bonuses;
    }

    public function awardedTypes(): array
    {
        $types = AffiliateConversion::query()->forOwner()
            ->whereNotNull('performance_bonus_key')
            ->whereNotNull('metadata->bonus_type')
            ->toBase()
            ->select('metadata->bonus_type as bonus_type')
            ->distinct()
            ->pluck('bonus_type');

        $options = [];

        foreach ($types as $type) {
            if (! is_string($type) || $type === '') {
                continue;
            }

            $options[$type] = CommissionRuleType::tryFrom($type)?->label() ?? $type;
        }

        ksort($options);

        return $options;
    }

    public function getLeaderboard(
        ?CarbonImmutable $from = null,
        ?CarbonImmutable $to = null,
        int $limit = 10
    ): array {
        $from = $from ?? CarbonImmutable::now()->startOfMonth();
        $period = ReportingValuationPeriod::endingAt($to ?? $from->endOfMonth());
        $to = $period->observedUntil;

        $conversion = new AffiliateConversion;
        $reference = app(MerchantIdentity::class)->ownerTable();
        $connection = $conversion->getConnection();

        if ($reference->connectionIdentity !== spl_object_id($connection)) {
            throw new LogicException('Performance bonus queries require a shared database connection.');
        }

        $conversionsTable = $conversion->getTable();
        $affiliatesTable = $reference->table;
        $grammar = $connection->getQueryGrammar();
        $purposeColumn = $grammar->wrap("{$affiliatesTable}.purpose");

        $query = $connection->table($conversionsTable)
            ->join($affiliatesTable, static function (JoinClause $join) use ($conversionsTable, $affiliatesTable): void {
                $join->on("{$conversionsTable}.affiliate_id", '=', "{$affiliatesTable}.id");

                foreach (['owner_type', 'owner_id'] as $column) {
                    $left = "{$conversionsTable}.{$column}";
                    $right = "{$affiliatesTable}.{$column}";
                    $join->where(static fn ($query) => $query->whereColumn($left, $right)
                        ->orWhere(static fn ($query) => $query->whereNull($left)->whereNull($right)));
                }
            })
            ->select([
                "{$affiliatesTable}.id as affiliate_id",
                "{$affiliatesTable}.name as affiliate_name",
                "{$affiliatesTable}.code as affiliate_code",
                "{$conversionsTable}.commission_currency as currency",
                new IdentifierExpression('SUM(COALESCE(%s, 0)) as total_revenue', ["{$conversionsTable}.value_minor"]),
                new IdentifierExpression('COUNT(CASE WHEN %s IS NULL AND COALESCE(%s, \'\') <> \'upline\' AND COALESCE(%s, \'\') NOT IN (\'reward_award\', \'performance_bonus\') AND %s IS NULL THEN 1 END) as total_conversions', [
                    "{$conversionsTable}.parent_conversion_id",
                    "{$conversionsTable}.channel",
                    "{$conversionsTable}.conversion_type",
                    "{$conversionsTable}.performance_bonus_key",
                ]),
                new IdentifierExpression('SUM(%s) as total_commissions', ["{$conversionsTable}.commission_minor"]),
            ])
            ->whereBetween("{$conversionsTable}.occurred_at", [$from, $to])
            ->whereIn("{$conversionsTable}.status", [ApprovedConversion::value(), PaidConversion::value()])
            ->where("{$affiliatesTable}.status", Active::$name)
            ->where(static function ($query) use ($affiliatesTable, $purposeColumn): void {
                $query->whereNull("{$affiliatesTable}.purpose")
                    ->orWhereRaw("LOWER(TRIM({$purposeColumn})) = ?", ['general']);
            })
            ->groupBy("{$affiliatesTable}.id", "{$affiliatesTable}.name", "{$affiliatesTable}.code", "{$conversionsTable}.commission_currency");

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            $owner = OwnerContext::resolve();
            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                'Performance bonus queries require an owner context or explicit global context.',
            );

            $includeGlobal = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();

            OwnerQuery::applyToQueryBuilder(
                $query,
                $owner,
                $includeGlobal,
                "{$conversionsTable}.owner_type",
                "{$conversionsTable}.owner_id",
            );
            OwnerQuery::applyToQueryBuilder(
                $query,
                $owner,
                $includeGlobal,
                "{$affiliatesTable}.owner_type",
                "{$affiliatesTable}.owner_id",
            );
        }

        $entries = [];
        $currencies = [];

        foreach ($query->get() as $row) {
            $id = (string) $row->affiliate_id;
            $currency = MoneyFormatter::normalizeCurrency(
                is_string($row->currency) && mb_trim($row->currency) !== ''
                    ? $row->currency
                    : RevenueVolume::default(),
            );
            $currencies[$currency] = true;
            $entries[$id] ??= [
                'affiliate_id' => $id,
                'affiliate_name' => (string) $row->affiliate_name,
                'affiliate_code' => (string) $row->affiliate_code,
                'total_conversions' => 0,
                'revenue' => [],
                'commissions' => [],
            ];
            $entries[$id]['total_conversions'] = RevenueVolume::addMinor($entries[$id]['total_conversions'], $row->total_conversions);
            $entries[$id]['revenue'][$currency] = RevenueVolume::addMinor($entries[$id]['revenue'][$currency] ?? 0, $row->total_revenue);
            $entries[$id]['commissions'][$currency] = RevenueVolume::addMinor($entries[$id]['commissions'][$currency] ?? 0, $row->total_commissions);
        }

        $display = count($currencies) === 1 ? (string) array_key_first($currencies) : RevenueVolume::default();
        $converter = app(CurrencyConverter::class)->forReport();
        $results = [];

        foreach ($entries as $entry) {
            $revenue = $converter->totalMinor($entry['revenue'], $display, $period->valuationDate);
            $commissions = $converter->totalMinor($entry['commissions'], $display, $period->valuationDate);

            if ($revenue === null || $commissions === null) {
                throw new FinancialValuationUnavailable('Reporting leaderboard requires complete currency valuation.');
            }

            $results[] = [
                'rank' => 0,
                'affiliate_id' => $entry['affiliate_id'],
                'affiliate_name' => $entry['affiliate_name'],
                'affiliate_code' => $entry['affiliate_code'],
                'total_revenue' => $revenue,
                'total_conversions' => $entry['total_conversions'],
                'total_commissions' => $commissions,
                'avg_order_value' => $entry['total_conversions'] > 0 ? round($revenue / $entry['total_conversions'], 2) : 0.0,
                'currency' => $display,
                'converted' => count($currencies) > 1,
            ];
        }

        usort($results, static fn (array $left, array $right): int => [$right['total_revenue'], $left['affiliate_id']] <=> [$left['total_revenue'], $right['affiliate_id']]);

        $results = array_slice($results, 0, max(0, $limit));

        foreach ($results as $index => &$entry) {
            $entry['rank'] = $index + 1;
        }

        unset($entry);

        return $results;
    }
}
