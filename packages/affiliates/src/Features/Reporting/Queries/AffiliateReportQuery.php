<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Reporting\Queries;

use AIArmada\Affiliates\Features\Attribution\Api\AttributionReportingReader;
use AIArmada\Affiliates\Features\Attribution\Api\TouchpointReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReportingReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReportRow;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateDirectory;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReportingReader;
use AIArmada\Affiliates\Features\Reporting\Api\ReportingApi;
use AIArmada\CommerceSupport\Support\CurrencyConverter;
use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use AIArmada\CommerceSupport\Support\ReportingValuationPeriod;
use DateTimeInterface;
use Illuminate\Support\Collection;
use LogicException;

final readonly class AffiliateReportQuery implements ReportingApi
{
    public function __construct(private CurrencyConverter $converter, private TouchpointReader $touchpoints, private AttributionReportingReader $attributions, private ConversionReportingReader $conversions) {}

    /**
     * Money legs are grouped by the conversion currency. Single-currency
     * results pass raw sums through untouched; mixed-currency totals are
     * converted to the default currency for display, or null when a rate
     * is missing so callers render the per-currency breakdown instead.
     *
     * @return array{attributions: int, observed_until: string, conversions: int, revenue_minor: int|null, commission_minor: int|null, currency: string, converted: bool, conversion: array{currency: string, as_of: string|null, source: string|null, rate_dates: array<string, string|null>|null}|null, valuation_failures: array<string, 'rate_unavailable'|'numeric_limit'|'invalid_amount'>, by_currency: array<string, array{conversions: int, revenue_minor: int, commission_minor: int}>}
     */
    public function getSummary(DateTimeInterface $startDate, DateTimeInterface $endDate): array
    {
        $period = ReportingValuationPeriod::endingAt($endDate);
        $rows = collect($this->conversions->money($startDate, $period->observedUntil));

        $attributions = $this->attributions->countWindow($startDate, $period->observedUntil);

        $totals = $this->summarizeMoney($rows, $this->converter->forReport(), $period->valuationDate);

        return [
            'attributions' => $attributions,
            'observed_until' => $period->observedUntil->format('Y-m-d\TH:i:s.uP'),
            ...$totals,
        ];
    }

    /**
     * @return array<int, array{affiliate_id: string, affiliate_code: string, name: string|null, currency: string, conversions: int, revenue_minor: int, commission_minor: int}>
     */
    public function getTopAffiliates(DateTimeInterface $startDate, DateTimeInterface $endDate, int $limit = 10): array
    {
        $period = ReportingValuationPeriod::endingAt($endDate);
        $rows = collect($this->conversions->byAffiliate($startDate, $period->observedUntil));

        $affiliateNamesById = app(AffiliateReportingReader::class)->names(array_values($rows->map(static fn (ConversionReportRow $row): string => (string) $row->affiliateId)->all()));

        $default = $this->defaultCurrency();
        $converter = $this->converter->forReport();

        return $rows
            ->map(fn (ConversionReportRow $row): array => [
                'affiliate_id' => (string) $row->affiliateId,
                'affiliate_code' => (string) $row->affiliateCode,
                'name' => $affiliateNamesById[(string) $row->affiliateId] ?? null,
                'currency' => $this->normalizeCurrency($row->currency ?? null),
                'conversions' => (int) $row->conversions,
                'revenue_minor' => (int) $row->revenueMinor,
                'commission_minor' => (int) $row->commissionMinor,
            ])
            ->sort(function (array $left, array $right) use ($default, $period, $converter): int {
                $leftRank = $converter->convertMinor($left['commission_minor'], $left['currency'], $default, $period->valuationDate);
                $rightRank = $converter->convertMinor($right['commission_minor'], $right['currency'], $default, $period->valuationDate);

                if ($leftRank === null && $rightRank === null) {
                    return [$left['currency'], $right['commission_minor'], $left['affiliate_id']]
                        <=> [$right['currency'], $left['commission_minor'], $right['affiliate_id']];
                }

                if ($leftRank === null) {
                    return 1;
                }

                if ($rightRank === null) {
                    return -1;
                }

                return [$rightRank, $left['affiliate_id']] <=> [$leftRank, $right['affiliate_id']];
            })
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{date: string, currency: string, conversions: int, revenue_minor: int, commission_minor: int}>
     */
    public function getConversionTrend(DateTimeInterface $startDate, DateTimeInterface $endDate): array
    {
        $period = ReportingValuationPeriod::endingAt($endDate);
        $rows = collect($this->conversions->byDay($startDate, $period->observedUntil));

        return $rows
            ->map(fn (ConversionReportRow $row): array => [
                'date' => (string) $row->date,
                'currency' => $this->normalizeCurrency($row->currency ?? null),
                'conversions' => (int) $row->conversions,
                'revenue_minor' => (int) $row->revenueMinor,
                'commission_minor' => (int) $row->commissionMinor,
            ])
            ->all();
    }

    /**
     * @return array{sources: array<string, int>, campaigns: array<string, int>}
     */
    public function getTrafficSources(DateTimeInterface $startDate, DateTimeInterface $endDate): array
    {
        $period = ReportingValuationPeriod::endingAt($endDate);

        return $this->conversions->traffic($startDate, $period->observedUntil)->toArray();
    }

    /**
     * @return array<int, array{subject_type: string, subject_key: string, subject_title_snapshot: string|null, visits: int, attributions: int, conversions: int, revenue_minor: int|null, commission_minor: int|null, currency: string, converted: bool, conversion: array{currency: string, as_of: string|null, source: string|null, rate_dates: array<string, string|null>|null}|null, valuation_failures: array<string, 'rate_unavailable'|'numeric_limit'|'invalid_amount'>, by_currency: array<string, array{conversions: int, revenue_minor: int, commission_minor: int}>}>
     */
    public function getTopSubjects(DateTimeInterface $startDate, DateTimeInterface $endDate, int $limit = 10): array
    {
        $period = ReportingValuationPeriod::endingAt($endDate);
        $converter = $this->converter->forReport();
        $subjects = [];
        $moneyBySubject = [];

        $visitRows = $this->touchpoints->subjectVisits($startDate, $period->observedUntil);

        foreach ($visitRows as $row) {
            $key = $this->subjectKey((string) $row['subject_type'], (string) $row['subject_key']);

            $subjects[$key] = [
                'subject_type' => (string) $row['subject_type'],
                'subject_key' => (string) $row['subject_key'],
                'subject_title_snapshot' => $this->nullableString($row['subject_title_snapshot']),
                'visits' => (int) $row['visits'],
                'attributions' => 0,
                'conversions' => 0,
                'revenue_minor' => 0,
                'commission_minor' => 0,
            ];
        }

        $attributionRows = $this->attributions->subjectCounts($startDate, $period->observedUntil);

        foreach ($attributionRows as $row) {
            $key = $this->subjectKey((string) $row['subject_type'], (string) $row['subject_key']);

            $subjects[$key] ??= [
                'subject_type' => (string) $row['subject_type'],
                'subject_key' => (string) $row['subject_key'],
                'subject_title_snapshot' => $this->nullableString($row['subject_title_snapshot']),
                'visits' => 0,
                'attributions' => 0,
                'conversions' => 0,
                'revenue_minor' => 0,
                'commission_minor' => 0,
            ];

            $subjects[$key]['subject_title_snapshot'] ??= $this->nullableString($row['subject_title_snapshot']);
            $subjects[$key]['attributions'] = (int) $row['attributions'];
        }

        $conversionRows = $this->conversions->bySubject($startDate, $period->observedUntil);

        foreach ($conversionRows as $row) {
            $key = $this->subjectKey((string) $row->subjectType, (string) $row->subjectKey);

            $subjects[$key] ??= [
                'subject_type' => (string) $row->subjectType,
                'subject_key' => (string) $row->subjectKey,
                'subject_title_snapshot' => $this->nullableString($row->subjectTitleSnapshot),
                'visits' => 0,
                'attributions' => 0,
                'conversions' => 0,
                'revenue_minor' => 0,
                'commission_minor' => 0,
            ];

            $subjects[$key]['subject_title_snapshot'] ??= $this->nullableString($row->subjectTitleSnapshot);
            $moneyBySubject[$key][] = $row;
        }

        foreach ($moneyBySubject as $key => $moneyRows) {
            if (! isset($subjects[$key])) {
                throw new LogicException('Conversion totals have no matching subject.');
            }

            $totals = $this->summarizeMoney(collect($moneyRows), $converter, $period->valuationDate);

            $subjects[$key]['conversions'] = $totals['conversions'];
            $subjects[$key]['revenue_minor'] = $totals['revenue_minor'];
            $subjects[$key]['commission_minor'] = $totals['commission_minor'];
            $subjects[$key]['currency'] = $totals['currency'];
            $subjects[$key]['converted'] = $totals['converted'];
            $subjects[$key]['conversion'] = $totals['conversion'];
            $subjects[$key]['valuation_failures'] = $totals['valuation_failures'];
            $subjects[$key]['by_currency'] = $totals['by_currency'];
        }

        foreach ($subjects as $key => $subject) {
            $subjects[$key] = [...$subject, 'currency' => $subject['currency'] ?? $this->defaultCurrency(), 'converted' => $subject['converted'] ?? false, 'conversion' => $subject['conversion'] ?? null, 'valuation_failures' => $subject['valuation_failures'] ?? [], 'by_currency' => $subject['by_currency'] ?? []];
        }

        $rows = array_values($subjects);

        usort($rows, function (array $left, array $right): int {
            $leftKey = $left['subject_type'] . '|' . $left['subject_key'];
            $rightKey = $right['subject_type'] . '|' . $right['subject_key'];

            return [$right['conversions'], $right['revenue_minor'] ?? -1, $right['visits'], $right['attributions'], $leftKey]
                <=> [$left['conversions'], $left['revenue_minor'] ?? -1, $left['visits'], $left['attributions'], $rightKey];
        });

        return array_slice($rows, 0, $limit);
    }

    /**
     * @return array<string, mixed>
     */
    public function affiliateSummary(string $affiliateId): array
    {
        $affiliate = app(AffiliateDirectory::class)->findById($affiliateId);

        if (! $affiliate) {
            return [];
        }

        $moneyRows = collect($this->conversions->money(affiliateId: $affiliateId));

        $money = $this->summarizeMoney($moneyRows, $this->converter->forReport());

        $totalCommission = $money['commission_minor'];
        $totalRevenue = $money['revenue_minor'];
        $conversionCount = $money['conversions'];
        $ltv = $conversionCount > 0 && $totalRevenue !== null ? ($totalRevenue / $conversionCount) : null;

        $utm = $this->conversions->traffic(affiliateId: $affiliateId)->toArray();

        $attributionCount = $this->attributions->count($affiliateId);

        $funnel = [
            'attributions' => $attributionCount,
            'conversions' => $conversionCount,
            'conversion_rate' => $conversionCount > 0 && $attributionCount > 0
                ? round(($conversionCount / $attributionCount) * 100, 2)
                : 0,
        ];

        return [
            'affiliate' => [
                'id' => $affiliate->id,
                'code' => $affiliate->code,
                'name' => $affiliate->name,
            ],
            'totals' => [
                'commission_minor' => $totalCommission,
                'revenue_minor' => $totalRevenue,
                'conversions' => $conversionCount,
                'ltv_minor' => $ltv === null ? null : (int) $ltv,
                'currency' => $money['currency'],
                'converted' => $money['converted'],
                'conversion' => $money['conversion'],
                'valuation_failures' => $money['valuation_failures'],
                'by_currency' => $money['by_currency'],
            ],
            'funnel' => $funnel,
            'utm' => $utm,
        ];
    }

    /**
     * Fold per-currency aggregate rows into display totals.
     *
     * @param  Collection<int, ConversionReportRow>  $rows
     * @return array{conversions: int, revenue_minor: int|null, commission_minor: int|null, currency: string, converted: bool, conversion: array{currency: string, as_of: string|null, source: string|null, rate_dates: array<string, string|null>|null}|null, valuation_failures: array<string, 'rate_unavailable'|'numeric_limit'|'invalid_amount'>, by_currency: array<string, array{conversions: int, revenue_minor: int, commission_minor: int}>}
     */
    private function summarizeMoney(Collection $rows, CurrencyConverter $converter, ?DateTimeInterface $asOf = null): array
    {
        $byCurrency = [];
        $conversions = 0;

        foreach ($rows as $row) {
            $currency = $this->normalizeCurrency($row->currency ?? null);

            $byCurrency[$currency] ??= ['conversions' => 0, 'revenue_minor' => 0, 'commission_minor' => 0];
            $byCurrency[$currency]['conversions'] += (int) $row->conversions;
            $byCurrency[$currency]['revenue_minor'] = MoneyNormalizer::addMinor($byCurrency[$currency]['revenue_minor'], $row->revenueMinor);
            $byCurrency[$currency]['commission_minor'] = MoneyNormalizer::addMinor($byCurrency[$currency]['commission_minor'], $row->commissionMinor);
            $conversions += (int) $row->conversions;
        }

        if (count($byCurrency) === 1) {
            $only = (string) array_key_first($byCurrency);
            $single = $byCurrency[$only] ?? ['conversions' => 0, 'revenue_minor' => 0, 'commission_minor' => 0];

            return [
                'conversions' => $conversions,
                'revenue_minor' => $single['revenue_minor'],
                'commission_minor' => $single['commission_minor'],
                'currency' => $only,
                'converted' => false,
                'conversion' => null,
                'valuation_failures' => [],
                'by_currency' => $byCurrency,
            ];
        }

        $default = $this->defaultCurrency();
        $revenueByCurrency = [];
        $commissionByCurrency = [];

        foreach ($byCurrency as $currency => $money) {
            $revenueByCurrency[$currency] = $money['revenue_minor'];
            $commissionByCurrency[$currency] = $money['commission_minor'];
        }

        $revenue = $converter->totalMinorResult($revenueByCurrency, $default, $asOf);
        $commission = $converter->totalMinorResult($commissionByCurrency, $default, $asOf);
        $failures = array_filter(['revenue' => $revenue['failure'], 'commission' => $commission['failure']], static fn (?string $failure): bool => $failure !== null);
        $complete = $revenue['amount_minor'] !== null && $commission['amount_minor'] !== null;
        $converted = $complete && $byCurrency !== [];

        return [
            'conversions' => $conversions,
            'revenue_minor' => $complete ? $revenue['amount_minor'] : null,
            'commission_minor' => $complete ? $commission['amount_minor'] : null,
            'currency' => $default,
            'converted' => $converted,
            'conversion' => $converted ? $revenue['conversion'] : null,
            'valuation_failures' => $failures,
            'by_currency' => $byCurrency,
        ];
    }

    private function normalizeCurrency(mixed $value): string
    {
        if (! is_string($value) || mb_trim($value) === '') {
            return $this->defaultCurrency();
        }

        return mb_strtoupper(mb_trim($value));
    }

    private function defaultCurrency(): string
    {
        return mb_strtoupper((string) config('affiliates.currency.default', 'MYR'));
    }

    private function subjectKey(string $subjectType, string $subjectKey): string
    {
        return $subjectType . '|' . $subjectKey;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
