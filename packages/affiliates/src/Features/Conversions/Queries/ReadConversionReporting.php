<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionReportingReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReportingReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReportRow;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionTrafficBreakdown;
use AIArmada\Affiliates\Features\Conversions\Api\VoucherConversionRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReportingReader;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use LogicException;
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
        return $this->project($this->window($start, $end, $affiliateId)
            ->selectRaw('commission_currency AS currency, COUNT(CASE WHEN parent_conversion_id IS NULL THEN 1 END) AS conversions, COALESCE(SUM(value_minor), 0) AS revenue_minor, COALESCE(SUM(commission_minor), 0) AS commission_minor')
            ->groupBy('commission_currency')->get());
    }

    public function byAffiliate(DateTimeInterface $start, DateTimeInterface $end): array
    {
        return $this->project($this->window($start, $end)
            ->selectRaw('affiliate_id, MAX(affiliate_code) AS affiliate_code, commission_currency AS currency, COUNT(CASE WHEN parent_conversion_id IS NULL THEN 1 END) AS conversions, COALESCE(SUM(value_minor), 0) AS revenue_minor, COALESCE(SUM(commission_minor), 0) AS commission_minor')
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
                new Expression('SUM(COALESCE(affiliate_conversions.value_minor, 0)) AS revenue_minor'),
                new Expression('COUNT(CASE WHEN affiliate_conversions.parent_conversion_id IS NULL THEN affiliate_conversions.id END) AS conversions'),
                $connection->raw('0 AS commission_minor'),
            ])
            ->whereBetween("{$conversionsTable}.occurred_at", [$start, $end])
            ->where("{$conversionsTable}.status", ApprovedConversion::value())
            ->where("{$affiliatesTable}.status", Active::$name)
            ->whereNull("{$affiliatesTable}.paused_at")
            ->whereNull("{$affiliatesTable}.deactivated_at")
            ->where(static function ($query) use ($affiliatesTable, $purposeColumn): void {
                $query->whereNull("{$affiliatesTable}.purpose")
                    ->orWhereRaw("LOWER(TRIM({$purposeColumn})) = ?", ['general']);
            })
            ->groupBy("{$affiliatesTable}.id", "{$affiliatesTable}.name", "{$conversionsTable}.commission_currency");

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            $includeGlobal = $includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();
            $owner = OwnerContext::resolve();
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

        return $this->project($query->get());
    }

    public function byDay(DateTimeInterface $start, DateTimeInterface $end): array
    {
        return $this->project($this->window($start, $end)
            ->selectRaw('DATE(occurred_at) AS date, commission_currency AS currency, COUNT(CASE WHEN parent_conversion_id IS NULL THEN 1 END) AS conversions, COALESCE(SUM(value_minor), 0) AS revenue_minor, COALESCE(SUM(commission_minor), 0) AS commission_minor')
            ->groupBy('date', 'commission_currency')->orderBy('date')->get());
    }

    public function bySubject(DateTimeInterface $start, DateTimeInterface $end): array
    {
        return $this->project($this->window($start, $end)
            ->whereNotNull('subject_type')->whereNotNull('subject_key')
            ->selectRaw('subject_type, subject_key, MAX(subject_title_snapshot) AS subject_title_snapshot, commission_currency AS currency, COUNT(CASE WHEN parent_conversion_id IS NULL THEN 1 END) AS conversions, COALESCE(SUM(value_minor), 0) AS revenue_minor, COALESCE(SUM(commission_minor), 0) AS commission_minor')
            ->groupBy('subject_type', 'subject_key', 'commission_currency')->get());
    }

    public function traffic(?DateTimeInterface $start = null, ?DateTimeInterface $end = null, ?string $affiliateId = null): ConversionTrafficBreakdown
    {
        $model = new AffiliateConversion;
        $this->attributions->assertSharedConnection(spl_object_id($model->getConnection()));
        $conversions = $model->getTable();
        $attributions = 'affiliate_attributions';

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
            ->selectRaw('source, campaign, COUNT(CASE WHEN parent_conversion_id IS NULL THEN 1 END) AS conversions')
            ->groupBy("{$attributions}.source", "{$attributions}.campaign")->get();

        $sources = [];
        $campaigns = [];

        foreach ($rows as $row) {
            $source = $row->getAttribute('source');

            if (is_string($source) && $source !== '') {
                $sources[$source] = ($sources[$source] ?? 0) + (int) $row->getAttribute('conversions');
            }

            $campaign = $row->getAttribute('campaign');

            if (is_string($campaign) && $campaign !== '') {
                $campaigns[$campaign] = ($campaigns[$campaign] ?? 0) + (int) $row->getAttribute('conversions');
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

    /**
     * @param  iterable<object>  $rows
     * @return list<ConversionReportRow>
     */
    private function project(iterable $rows): array
    {
        $value = static function (object $row, string $key) use (&$value): mixed {
            return $row instanceof AffiliateConversion
                ? $row->getAttribute($key)
                : (get_object_vars($row)[$key] ?? null);
        };

        $projected = [];

        foreach ($rows as $row) {
            $currency = $value($row, 'currency');
            $affiliateId = $value($row, 'affiliate_id');
            $affiliateCode = $value($row, 'affiliate_code');
            $affiliateName = $value($row, 'affiliate_name');
            $date = $value($row, 'date');
            $subjectType = $value($row, 'subject_type');
            $subjectKey = $value($row, 'subject_key');
            $subjectTitleSnapshot = $value($row, 'subject_title_snapshot');

            $projected[] = new ConversionReportRow(
                currency: $currency === null ? null : (string) $currency,
                conversions: (int) $value($row, 'conversions'),
                revenueMinor: (int) $value($row, 'revenue_minor'),
                commissionMinor: (int) $value($row, 'commission_minor'),
                affiliateId: $affiliateId === null ? null : (string) $affiliateId,
                affiliateCode: $affiliateCode === null ? null : (string) $affiliateCode,
                affiliateName: $affiliateName === null ? null : (string) $affiliateName,
                date: $date === null ? null : (string) $date,
                subjectType: $subjectType === null ? null : (string) $subjectType,
                subjectKey: $subjectKey === null ? null : (string) $subjectKey,
                subjectTitleSnapshot: $subjectTitleSnapshot === null ? null : (string) $subjectTitleSnapshot,
            );
        }

        return $projected;
    }
}
