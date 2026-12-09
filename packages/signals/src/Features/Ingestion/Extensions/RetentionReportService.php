<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\RetentionReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class RetentionReportService implements ReportInterface, RetentionReportRead
{
    public function type(): string
    {
        return 'retention';
    }

    public function name(): string
    {
        return 'Retention';
    }

    public function __construct(
        private readonly SignalSegmentReportFilter $segmentReportFilter,
        private readonly ReportConfiguration $configuration,
    ) {}

    /**
     * @return array{cohorts:int,identities:int,windows:list<array{days:int,retained:int,avg_retention_rate:float}>}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);

        return $this->summarize(
            $this->cohorts($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'], $context['retention_windows']),
            $context['retention_windows'],
        );
    }

    /**
     * Build the summary and cohort rows from a single cohort query.
     *
     * @return array{
     *     summary: array{cohorts:int,identities:int,windows:list<array{days:int,retained:int,avg_retention_rate:float}>},
     *     rows: list<array{cohort_date:string,cohort_size:int,windows:list<array{days:int,retained:int,retention_rate:float}>}>
     * }
     */
    public function report(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
        $cohorts = $this->cohorts($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'], $context['retention_windows']);

        return [
            'summary' => $this->summarize($cohorts, $context['retention_windows']),
            'rows' => array_values($cohorts->all()),
        ];
    }

    /**
     * @param  Collection<int, array{cohort_date:string,cohort_size:int,windows:non-empty-list<array{days:int,retained:int,retention_rate:float}>}>  $cohorts
     * @param  list<int>  $retentionWindows
     * @return array{cohorts:int,identities:int,windows:list<array{days:int,retained:int,avg_retention_rate:float}>}
     */
    private function summarize(Collection $cohorts, array $retentionWindows): array
    {
        $windows = array_map(function (int $days) use ($cohorts): array {
            $retained = (int) $cohorts->sum(function (array $row) use ($days): int {
                foreach ($row['windows'] as $window) {
                    if ($window['days'] === $days) {
                        return $window['retained'];
                    }
                }

                return 0;
            });
            $avgRetentionRate = $this->rate($retained, (int) $cohorts->sum('cohort_size'));

            return [
                'days' => $days,
                'retained' => $retained,
                'avg_retention_rate' => round((float) $avgRetentionRate, 2),
            ];
        }, $retentionWindows);

        return [
            'cohorts' => $cohorts->count(),
            'identities' => (int) $cohorts->sum('cohort_size'),
            'windows' => $windows,
        ];
    }

    /**
     * @return list<array{cohort_date:string,cohort_size:int,windows:list<array{days:int,retained:int,retention_rate:float}>}>
     */
    public function rows(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);

        return array_values($this->cohorts($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'], $context['retention_windows'])
            ->all());
    }

    /**
     * @param  list<int>  $retentionWindows
     * @return Collection<int, array{cohort_date:string,cohort_size:int,windows:non-empty-list<array{days:int,retained:int,retention_rate:float}>}>
     */
    private function cohorts(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, array $retentionWindows): Collection
    {
        [$from, $until] = $this->resolveBounds($from, $until);

        $query = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId)->reorder();
        $windows = $query->getModel()->getConnection()->query()->selectRaw(
            'unnest(?::integer[]) AS days',
            ['{' . implode(',', $retentionWindows) . '}'],
        );

        $rows = $query->crossJoinSub($windows, 'retention_windows')
            ->selectRaw('CAST(first_seen_at AS date) AS cohort_date')
            ->selectRaw('retention_windows.days AS days')
            ->selectRaw('COUNT(*) AS cohort_size')
            ->selectRaw("COUNT(*) FILTER (WHERE last_seen_at >= first_seen_at + (retention_windows.days * INTERVAL '1 day')) AS retained")
            ->groupByRaw('CAST(first_seen_at AS date)')
            ->groupBy('retention_windows.days')
            ->orderByDesc('cohort_date')
            ->orderBy('retention_windows.days')
            ->toBase()
            ->get();

        $cohorts = [];

        foreach ($rows as $row) {
            $cohortDate = (string) $row->cohort_date;
            $cohortSize = (int) $row->cohort_size;
            $retained = (int) $row->retained;
            $cohorts[$cohortDate] ??= [
                'cohort_date' => $cohortDate,
                'cohort_size' => $cohortSize,
                'windows' => [],
            ];
            $cohorts[$cohortDate]['windows'][] = [
                'days' => (int) $row->days,
                'retained' => $retained,
                'retention_rate' => $this->rate($retained, $cohortSize),
            ];
        }

        return collect(array_values($cohorts));
    }

    private function rate(int $numerator, int $denominator): float
    {
        if ($denominator === 0) {
            return 0.0;
        }

        return round(($numerator / $denominator) * 100, 2);
    }

    /**
     * @return Builder<SignalIdentity>
     */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId): Builder
    {
        return $this->segmentReportFilter->applyToIdentityQuery(SignalIdentity::query(), $signalSegmentId)
            ->whereNotNull('first_seen_at')
            ->when(
                filled($trackedPropertyId),
                fn (Builder $query): Builder => $query->where('tracked_property_id', $trackedPropertyId)
            )
            ->when(
                filled($from),
                fn (Builder $query): Builder => $query->whereDate('first_seen_at', '>=', (string) $from)
            )
            ->when(
                filled($until),
                fn (Builder $query): Builder => $query->whereDate('first_seen_at', '<=', (string) $until)
            )
            ->orderByDesc('first_seen_at');
    }

    /**
     * @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,retention_windows:list<int>}
     */
    private function resolveReportContext(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $savedReportId): array
    {
        $savedReport = $this->configuration->savedReport('retention', $savedReportId);
        $filters = $savedReport->filters ?? [];
        $settings = $savedReport->settings ?? [];

        return [
            'tracked_property_id' => $trackedPropertyId ?? $savedReport?->trackedPropertyId,
            'from' => $from ?? ($filters['date_from'] ?? null),
            'until' => $until ?? ($filters['date_to'] ?? null),
            'signal_segment_id' => $signalSegmentId ?? $savedReport?->segmentId,
            'retention_windows' => SavedSignalReportDefinition::retentionWindows($settings),
        ];
    }

    /**
     * @return array{string|null, string|null}
     */
    private function resolveBounds(?string $from, ?string $until): array
    {
        if (filled($from) || filled($until)) {
            return [$from, $until];
        }

        $windowDays = max(1, (int) config('signals.reporting.retention.default_window_days', 90));

        return [
            CarbonImmutable::now()->subDays($windowDays)->toDateString(),
            CarbonImmutable::now()->toDateString(),
        ];
    }
}
