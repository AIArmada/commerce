<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionReportingReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReportingReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReportRow;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionTrafficBreakdown;
use AIArmada\Affiliates\Features\Conversions\Api\VoucherConversionRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReportingReader;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Brick\Math\Exception\IntegerOverflowException;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Throwable;

final readonly class ReadConversionReporting implements ConversionReportingReader
{
    public function __construct(private AttributionReportingReader $attributions, private AffiliateReportingReader $affiliates) {}

    public function available(): bool
    {
        try {
            $model = new AffiliateConversion;

            return $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable());
        } catch (Throwable) {
            return false;
        }
    }

    public function money(?DateTimeInterface $start = null, ?DateTimeInterface $end = null, ?string $affiliateId = null): array
    {
        return $this->project($this->window($start, $end, $affiliateId)->toBase()
            ->selectRaw($this->moneyExpression())
            ->groupBy('commission_currency')->get());
    }

    public function byAffiliate(DateTimeInterface $start, DateTimeInterface $end): array
    {
        return $this->project($this->window($start, $end)->toBase()
            ->selectRaw('affiliate_id, MAX(affiliate_code) AS affiliate_code, ' . $this->moneyExpression())
            ->groupBy('affiliate_id', 'commission_currency')->get());
    }

    public function approvedCommercialByAffiliate(DateTimeInterface $start, DateTimeInterface $end, bool $includeGlobal): array
    {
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
                "{$conversionsTable}.commission_currency as currency",
                new IdentifierExpression('SUM(COALESCE(%s, 0)) as revenue_minor', ["{$conversionsTable}.value_minor"]),
                new IdentifierExpression('COUNT(CASE WHEN %s IS NULL AND COALESCE(%s, \'\') <> \'upline\' AND COALESCE(%s, \'\') NOT IN (\'reward_award\', \'performance_bonus\') AND %s IS NULL THEN %s END) as conversions', [
                    "{$conversionsTable}.parent_conversion_id",
                    "{$conversionsTable}.channel",
                    "{$conversionsTable}.conversion_type",
                    "{$conversionsTable}.performance_bonus_key",
                    "{$conversionsTable}.id",
                ]),
                $connection->raw('0 AS commission_minor'),
            ])
            ->whereBetween("{$conversionsTable}.occurred_at", [$start, $end])
            ->whereIn("{$conversionsTable}.status", [ApprovedConversion::value(), PaidConversion::value()])
            ->where("{$affiliatesTable}.status", Active::$name)
            ->whereNull("{$affiliatesTable}.paused_at")
            ->whereNull("{$affiliatesTable}.deactivated_at")
            ->where(static function ($query) use ($affiliatesTable, $purposeColumn): void {
                $query->whereNull("{$affiliatesTable}.purpose")
                    ->orWhereRaw("LOWER(TRIM({$purposeColumn})) = ?", ['general']);
            })
            ->groupBy("{$affiliatesTable}.id", "{$affiliatesTable}.name", "{$conversionsTable}.commission_currency");

        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');

        if ($config->enabled) {
            $includeGlobal = $includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();
            $owner = OwnerContext::resolveConfigured($config);
            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                'Performance bonus queries require an owner context or explicit global context.',
            );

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

        try {
            return $this->project($query->get());
        } catch (IntegerOverflowException | InvalidArgumentException $exception) {
            throw new FinancialValuationUnavailable('Approved revenue aggregate is not representable.', previous: $exception);
        }
    }

    public function byDay(DateTimeInterface $start, DateTimeInterface $end): array
    {
        return $this->project($this->window($start, $end)->toBase()
            ->selectRaw('DATE(occurred_at) AS date, ' . $this->moneyExpression())
            ->groupBy('date', 'commission_currency')->orderBy('date')->get());
    }

    public function bySubject(DateTimeInterface $start, DateTimeInterface $end): array
    {
        return $this->project($this->window($start, $end)
            ->whereNotNull('subject_type')->whereNotNull('subject_key')->toBase()
            ->selectRaw('subject_type, subject_key, MAX(subject_title_snapshot) AS subject_title_snapshot, ' . $this->moneyExpression())
            ->groupBy('subject_type', 'subject_key', 'commission_currency')->get());
    }

    public function traffic(?DateTimeInterface $start = null, ?DateTimeInterface $end = null, ?string $affiliateId = null): ConversionTrafficBreakdown
    {
        $model = new AffiliateConversion;
        $this->attributions->assertSharedConnection(spl_object_id($model->getConnection()));
        $conversions = $model->getTable();
        $attributions = (string) config('affiliates.database.tables.attributions', 'affiliate_attributions');

        $rows = $this->window($start, $end, $affiliateId)
            ->join($attributions, static function (JoinClause $join) use ($conversions, $attributions): void {
                $join->on("{$attributions}.id", '=', "{$conversions}.affiliate_attribution_id")
                    ->on("{$attributions}.affiliate_id", '=', "{$conversions}.affiliate_id");

                if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
                    foreach (['owner_type', 'owner_id'] as $column) {
                        $left = "{$attributions}.{$column}";
                        $right = "{$conversions}.{$column}";
                        $join->where(static fn ($query) => $query->whereColumn($left, $right)
                            ->orWhere(static fn ($query) => $query->whereNull($left)->whereNull($right)));
                    }
                }
            })
            ->toBase()
            ->select(new IdentifierExpression('%s AS source, %s AS campaign, COUNT(CASE WHEN %s IS NULL THEN 1 END) AS conversions', ["{$attributions}.source", "{$attributions}.campaign", "{$conversions}.parent_conversion_id"]))
            ->groupBy("{$attributions}.source", "{$attributions}.campaign")->get();

        $sources = [];
        $campaigns = [];

        foreach ($rows as $row) {
            if (is_string($row->source) && $row->source !== '') {
                $sources[$row->source] = ($sources[$row->source] ?? 0) + (int) $row->conversions;
            }

            if (is_string($row->campaign) && $row->campaign !== '') {
                $campaigns[$row->campaign] = ($campaigns[$row->campaign] ?? 0) + (int) $row->conversions;
            }
        }

        return new ConversionTrafficBreakdown($sources, $campaigns);
    }

    public function voucher(string $voucherCode, ?string $orderReference): ?VoucherConversionRecord
    {
        if (! $this->available()) {
            return null;
        }

        $query = AffiliateConversion::query()->forOwner()
            ->whereRaw('LOWER(voucher_code) = ?', [mb_strtolower($voucherCode)])
            ->orderByDesc('occurred_at')->orderByDesc('created_at')->orderByDesc('id');

        if ($orderReference !== null) {
            $query->whereRaw('LOWER(external_reference) = ?', [mb_strtolower($orderReference)]);
            $row = $query->first();
        } else {
            $matches = $query->limit(2)->get();
            $row = $matches->count() === 1 ? $matches->first() : null;
        }

        if ($row === null) {
            return null;
        }

        $affiliateName = $this->affiliates->nameFor(
            $row->affiliate_id,
            $row->owner_type,
            $row->owner_id,
            spl_object_id($row->getConnection()),
        );

        return new VoucherConversionRecord(
            affiliateId: $row->affiliate_id,
            affiliateCode: $row->affiliate_code,
            affiliateName: $affiliateName,
            attributionId: $row->affiliate_attribution_id,
            ownerType: $row->owner_type,
            ownerId: $row->owner_id,
            connectionIdentity: spl_object_id($row->getConnection()),
        );
    }

    /** @return Builder<AffiliateConversion> */
    private function window(?DateTimeInterface $start, ?DateTimeInterface $end, ?string $affiliateId = null): Builder
    {
        $model = new AffiliateConversion;
        $query = AffiliateConversion::query()->forOwner();

        if ($start !== null) {
            $query->where($model->qualifyColumn('occurred_at'), '>=', $start);
        }

        if ($end !== null) {
            $query->where($model->qualifyColumn('occurred_at'), '<=', $end);
        }

        if ($affiliateId !== null) {
            $query->where($model->qualifyColumn('affiliate_id'), $affiliateId);
        }

        return $query;
    }

    /** @return literal-string */
    private function moneyExpression(): string
    {
        return 'commission_currency AS currency, COUNT(CASE WHEN parent_conversion_id IS NULL AND COALESCE(channel, \'\') <> \'upline\' AND COALESCE(conversion_type, \'\') NOT IN (\'reward_award\', \'performance_bonus\') AND performance_bonus_key IS NULL THEN 1 END) AS conversions, COALESCE(SUM(value_minor), 0) AS revenue_minor, COALESCE(SUM(commission_minor), 0) AS commission_minor';
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @return list<ConversionReportRow>
     */
    private function project(Collection $rows): array
    {
        return array_values($rows->map(static fn (stdClass $row): ConversionReportRow => new ConversionReportRow(
            currency: isset($row->currency) ? (string) $row->currency : null,
            conversions: (int) $row->conversions,
            revenueMinor: MoneyNormalizer::checkedMinor($row->revenue_minor),
            commissionMinor: MoneyNormalizer::checkedMinor($row->commission_minor),
            affiliateId: isset($row->affiliate_id) ? (string) $row->affiliate_id : null,
            affiliateCode: isset($row->affiliate_code) ? (string) $row->affiliate_code : null,
            affiliateName: isset($row->affiliate_name) ? (string) $row->affiliate_name : null,
            date: isset($row->date) ? (string) $row->date : null,
            subjectType: isset($row->subject_type) ? (string) $row->subject_type : null,
            subjectKey: isset($row->subject_key) ? (string) $row->subject_key : null,
            subjectTitleSnapshot: isset($row->subject_title_snapshot) ? (string) $row->subject_title_snapshot : null,
        ))->all());
    }
}
