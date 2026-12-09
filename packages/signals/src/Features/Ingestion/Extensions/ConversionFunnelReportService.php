<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\ConversionFunnelReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Queries\SignalEventConditionQueryService;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\GoalDefinition;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\SavedReportSnapshot;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use AIArmada\Signals\Support\SignalCurrency;
use AIArmada\Signals\Support\SignalReportRevenue;
use AIArmada\Signals\Support\SignalRouteCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class ConversionFunnelReportService implements ConversionFunnelReportRead, ReportInterface
{
    public function type(): string
    {
        return 'conversion_funnel';
    }

    public function name(): string
    {
        return 'Conversion Funnel';
    }

    public function __construct(
        private readonly SignalSegmentReportFilter $segmentReportFilter,
        private readonly SignalEventConditionQueryService $conditionQueryService,
        private readonly ReportConfiguration $configuration,
    ) {}

    /**
     * @return array{started:int,completed:int,paid:int,started_label:string,completed_label:string,paid_label:string,start_to_complete_rate:float,complete_to_paid_rate:float,overall_rate:float,start_drop_off:int,complete_drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);

        return $this->summarize(
            $this->buildStages($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'], $context['saved_report']),
            $context['tracked_property_id'],
        );
    }

    /**
     * Build the summary and stage rows from a single funnel query.
     *
     * @return array{
     *     summary: array{started:int,completed:int,paid:int,started_label:string,completed_label:string,paid_label:string,start_to_complete_rate:float,complete_to_paid_rate:float,overall_rate:float,start_drop_off:int,complete_drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>},
     *     stages: list<array{label:string,event_name:string,count:int,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>
     * }
     */
    public function report(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
        $stages = $this->buildStages($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'], $context['saved_report']);

        return [
            'summary' => $this->summarize($stages, $context['tracked_property_id']),
            'stages' => $stages,
        ];
    }

    /**
     * @param  list<array{label:string,event_name:string,count:int,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>  $stages
     * @return array{started:int,completed:int,paid:int,started_label:string,completed_label:string,paid_label:string,start_to_complete_rate:float,complete_to_paid_rate:float,overall_rate:float,start_drop_off:int,complete_drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    private function summarize(array $stages, ?string $trackedPropertyId): array
    {
        if ($stages === []) {
            return [
                'started' => 0,
                'completed' => 0,
                'paid' => 0,
                'started_label' => 'Started',
                'completed_label' => 'Completed',
                'paid_label' => 'Completed',
                'start_to_complete_rate' => 0.0,
                'complete_to_paid_rate' => 0.0,
                'overall_rate' => 0.0,
                'start_drop_off' => 0,
                'complete_drop_off' => 0,
                ...SignalReportRevenue::shape($trackedPropertyId, []),
            ];
        }

        $entryStage = $stages[0];
        $middleStage = count($stages) > 1 ? $stages[count($stages) - 2] : $stages[0];
        $finalStage = $stages[count($stages) - 1];
        $secondStage = count($stages) > 1 ? $stages[1] : $stages[0];

        $started = $entryStage['count'];
        $completed = $middleStage['count'];
        $paid = $finalStage['count'];

        return [
            'started' => $started,
            'completed' => $completed,
            'paid' => $paid,
            'started_label' => $entryStage['label'],
            'completed_label' => $middleStage['label'],
            'paid_label' => $finalStage['label'],
            'start_to_complete_rate' => $this->rate($completed, $started),
            'complete_to_paid_rate' => $this->rate($paid, $completed),
            'overall_rate' => $this->rate($paid, $started),
            'start_drop_off' => max($started - $secondStage['count'], 0),
            'complete_drop_off' => max($completed - $paid, 0),
            ...SignalReportRevenue::shape($trackedPropertyId, $this->stageRevenueMap($finalStage), $finalStage['currency'] ?? null),
        ];
    }

    /**
     * @return list<array{label:string,event_name:string,count:int,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>
     */
    public function stages(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);

        return $this->buildStages($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'], $context['saved_report']);
    }

    /**
     * @return list<array{label:string,event_name:string,count:int,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>
     */
    private function buildStages(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?SavedReportSnapshot $savedReport): array
    {
        $steps = $this->resolveFunnelSteps($savedReport);

        if ($steps === []) {
            return [];
        }

        $progress = $this->calculateStageProgress($trackedPropertyId, $from, $until, $signalSegmentId, $steps, $savedReport);
        $propertyCurrency = filled($trackedPropertyId) ? SignalReportRevenue::propertyCurrency($trackedPropertyId) : null;

        $entryCount = null;
        $previousCount = null;
        $stages = [];

        foreach ($steps as $index => $step) {
            $count = $progress[$index]['count'] ?? 0;
            $entryCount ??= $count;
            $nextCount = $progress[$index + 1]['count'] ?? null;
            $revenue = $progress[$index]['revenue'] ?? [];
            ksort($revenue);

            $stages[] = [
                'label' => $step['label'],
                'event_name' => $step['event_name'],
                'count' => $count,
                'rate_from_previous' => $previousCount === null ? 100.0 : $this->rate($count, $previousCount),
                'rate_from_start' => $this->rate($count, $entryCount),
                'drop_off' => $nextCount === null ? 0 : max($count - $nextCount, 0),
                ...SignalReportRevenue::shape($trackedPropertyId, $revenue, $propertyCurrency),
            ];

            $previousCount = $count;
        }

        return $stages;
    }

    /**
     * @param  array{revenue_minor?:int,currency?:string,revenue?:array<string, int>}  $stage
     * @return array<string, int>
     */
    private function stageRevenueMap(array $stage): array
    {
        if (is_array($stage['revenue'] ?? null)) {
            return $stage['revenue'];
        }

        $currency = $stage['currency'] ?? SignalCurrency::default();

        return [$currency => (int) ($stage['revenue_minor'] ?? 0)];
    }

    /**
     * @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,saved_report:SavedReportSnapshot|null}
     */
    private function resolveReportContext(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $savedReportId): array
    {
        $savedReport = $this->configuration->savedReport('conversion_funnel', $savedReportId);
        $filters = $savedReport->filters ?? [];

        return [
            'tracked_property_id' => $trackedPropertyId ?? $savedReport?->trackedPropertyId,
            'from' => $from ?? ($filters['date_from'] ?? null),
            'until' => $until ?? ($filters['date_to'] ?? null),
            'signal_segment_id' => $signalSegmentId ?? $savedReport?->segmentId,
            'saved_report' => $savedReport,
        ];
    }

    /**
     * @param  list<array{label:string,event_name:string,event_category:string|null,condition_match_type:string,conditions:array<int, array<string, mixed>>|null}>  $steps
     * @return list<array{count:int,revenue:array<string, int>}>
     */
    private function calculateStageProgress(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, array $steps, ?SavedReportSnapshot $savedReport): array
    {
        $stepWindowMinutes = SavedSignalReportDefinition::stepWindowMinutes($savedReport?->settings);
        $counts = array_fill(0, count($steps), 0);
        $revenues = array_fill(0, count($steps), []);

        [$from, $until] = $this->resolveBounds($from, $until);
        $base = $this->baseQuery($trackedPropertyId, $from, $until, $signalSegmentId);
        $ctes = [];
        $bindings = [];
        $summaries = [];

        foreach ($steps as $index => $step) {
            $query = (clone $base)->where('event_name', $step['event_name']);

            if ($step['event_category'] !== null) {
                $query->where('event_category', $step['event_category']);
            }

            $this->conditionQueryService->apply($query, $step['conditions'], $step['condition_match_type']);

            $candidates = $query->select(['tracked_property_id', 'id', 'occurred_at', 'currency', 'revenue_minor'])
                ->selectRaw("CASE WHEN signal_identity_id IS NOT NULL THEN 'identity' WHEN signal_session_id IS NOT NULL THEN 'session' ELSE 'event' END AS actor_kind")
                ->selectRaw('COALESCE(signal_identity_id, signal_session_id, id) AS actor_id')
                ->toBase();

            $stage = 'stage_' . $index;
            $candidateSql = $candidates->toSql();
            $bindings = [...$bindings, ...$candidates->getBindings()];

            if ($index === 0) {
                $ctes[] = $stage . ' AS (SELECT DISTINCT ON (tracked_property_id, actor_kind, actor_id) candidates.*'
                    . ' FROM (' . $candidateSql . ') AS candidates'
                    . ' ORDER BY tracked_property_id, actor_kind, actor_id, occurred_at, id)';
            } else {
                $previous = 'stage_' . ($index - 1);
                $window = $stepWindowMinutes === null
                    ? ''
                    : " AND candidate.occurred_at <= prior.occurred_at + (? * INTERVAL '1 minute')";

                if ($stepWindowMinutes !== null) {
                    $bindings[] = $stepWindowMinutes;
                }

                $ctes[] = $stage . ' AS (SELECT next_event.* FROM ' . $previous . ' AS prior'
                    . ' CROSS JOIN LATERAL (SELECT candidate.* FROM (' . $candidateSql . ') AS candidate'
                    . ' WHERE candidate.tracked_property_id = prior.tracked_property_id'
                    . ' AND candidate.actor_kind = prior.actor_kind AND candidate.actor_id = prior.actor_id'
                    . ' AND (candidate.occurred_at, candidate.id) > (prior.occurred_at, prior.id)'
                    . $window
                    . ' ORDER BY candidate.occurred_at, candidate.id LIMIT 1) AS next_event)';
            }

            $summaries[] = 'SELECT ' . $index . ' AS stage_index, UPPER(currency) AS currency,'
                . ' COUNT(*) AS event_count, SUM(revenue_minor) AS revenue_minor FROM ' . $stage . ' GROUP BY UPPER(currency)';
        }

        $sql = 'WITH ' . implode(', ', $ctes) . ' ' . implode(' UNION ALL ', $summaries);
        $rows = $base->getModel()->getConnection()->select($sql, $bindings);

        foreach ($rows as $row) {
            $index = (int) $row->stage_index;
            $counts[$index] += (int) $row->event_count;

            if ($index === array_key_last($steps)) {
                $currency = SignalCurrency::code($row->currency);
                $revenues[$index][$currency] = ($revenues[$index][$currency] ?? 0) + (int) $row->revenue_minor;
            }
        }

        return array_map(
            static fn (int $count, array $revenue): array => [
                'count' => $count,
                'revenue' => $revenue,
            ],
            $counts,
            $revenues,
        );
    }

    /**
     * @return list<array{label:string,event_name:string,event_category:string|null,condition_match_type:string,conditions:array<int, array<string, mixed>>|null}>
     */
    private function resolveFunnelSteps(?SavedReportSnapshot $savedReport): array
    {
        $steps = SavedSignalReportDefinition::funnelSteps($savedReport?->settings);

        if ($steps !== []) {
            $resolvedSteps = $this->resolveConfiguredSteps($steps, $savedReport?->trackedPropertyId);

            if ($resolvedSteps !== []) {
                return $resolvedSteps;
            }
        }

        $configuredSteps = config('signals.defaults.starter_funnel', []);

        if (! is_array($configuredSteps)) {
            return $this->defaultFunnelSteps();
        }

        $normalizedSteps = [];
        $configuredSteps = array_values($configuredSteps);
        $finalIndex = array_key_last($configuredSteps);

        foreach ($configuredSteps as $index => $step) {
            if (! is_array($step)) {
                continue;
            }

            $eventName = $step['event_name'] ?? null;

            if (! is_string($eventName) || $eventName === '') {
                $eventName = $index === $finalIndex
                    ? (string) config('signals.defaults.primary_outcome_event_name', 'conversion.completed')
                    : (string) config('signals.defaults.page_view_event_name', 'page_view');
            }

            $eventCategory = $step['event_category'] ?? null;

            $normalizedSteps[] = [
                'label' => is_string($step['label'] ?? null) && $step['label'] !== ''
                    ? $step['label']
                    : $this->defaultFunnelSteps()[$index]['label'] ?? 'Step ' . ($index + 1),
                'event_name' => $eventName,
                'event_category' => is_string($eventCategory) && $eventCategory !== ''
                    ? $eventCategory
                    : null,
                'condition_match_type' => 'all',
                'conditions' => null,
            ];
        }

        if (count($normalizedSteps) >= 2) {
            return $normalizedSteps;
        }

        return $this->defaultFunnelSteps();
    }

    /**
     * @return list<array{label:string,event_name:string,event_category:string|null,condition_match_type:string,conditions:array<int, array<string, mixed>>|null}>
     */
    private function defaultFunnelSteps(): array
    {
        return [
            [
                'label' => 'Visited',
                'event_name' => (string) config('signals.defaults.page_view_event_name', 'page_view'),
                'event_category' => 'page_view',
                'condition_match_type' => 'all',
                'conditions' => null,
            ],
            [
                'label' => 'Explored Further',
                'event_name' => (string) config('signals.defaults.page_view_event_name', 'page_view'),
                'event_category' => 'page_view',
                'condition_match_type' => 'all',
                'conditions' => null,
            ],
            [
                'label' => 'Completed Outcome',
                'event_name' => (string) config('signals.defaults.primary_outcome_event_name', 'conversion.completed'),
                'event_category' => null,
                'condition_match_type' => 'all',
                'conditions' => null,
            ],
        ];
    }

    /**
     * @param  list<array{label:string,step_type:string,event_name:string|null,event_category:string|null,goal_slug:string|null,route_name:string|null,condition_match_type:string,conditions:array<int, array<string, mixed>>|null}>  $steps
     * @return list<array{label:string,event_name:string,event_category:string|null,condition_match_type:string,conditions:array<int, array<string, mixed>>|null}>
     */
    private function resolveConfiguredSteps(array $steps, ?string $trackedPropertyId): array
    {
        $goalSlugs = array_values(array_unique(array_filter(array_map(
            static fn (array $step): ?string => $step['goal_slug'],
            $steps,
        ))));

        $goalsBySlug = $this->configuration->goalsBySlug($trackedPropertyId, $goalSlugs);

        $resolved = [];

        foreach ($steps as $step) {
            $goal = $step['goal_slug'] !== null ? ($goalsBySlug[$step['goal_slug']] ?? null) : null;

            if ($goal instanceof GoalDefinition) {
                $resolved[] = [
                    'label' => $step['label'],
                    'event_name' => $goal->eventName,
                    'event_category' => $goal->eventCategory,
                    'condition_match_type' => 'all',
                    'conditions' => $goal->conditions,
                ];

                continue;
            }

            if ($step['route_name'] !== null) {
                $routeCondition = app(SignalRouteCatalog::class)->conditionForRouteName($step['route_name']);

                if ($routeCondition !== null) {
                    $routeConditions = $step['conditions'] ?? [];
                    array_unshift($routeConditions, $routeCondition);

                    $resolved[] = [
                        'label' => $step['label'],
                        'event_name' => (string) config('signals.defaults.page_view_event_name', 'page_view'),
                        'event_category' => 'page_view',
                        'condition_match_type' => $step['condition_match_type'],
                        'conditions' => $routeConditions,
                    ];
                }

                continue;
            }

            if ($step['event_name'] === null) {
                continue;
            }

            $resolved[] = [
                'label' => $step['label'],
                'event_name' => $step['event_name'],
                'event_category' => $step['event_category'],
                'condition_match_type' => $step['condition_match_type'],
                'conditions' => $step['conditions'],
            ];
        }

        return $resolved;
    }

    /**
     * @return Builder<SignalEvent>
     */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId): Builder
    {
        return $this->segmentReportFilter->applyToEventQuery(SignalEvent::query(), $signalSegmentId)
            ->when(
                filled($trackedPropertyId),
                fn (Builder $query): Builder => $query->where('tracked_property_id', $trackedPropertyId)
            )
            ->when(
                filled($from),
                fn (Builder $query): Builder => $query->whereDate('occurred_at', '>=', (string) $from)
            )
            ->when(
                filled($until),
                fn (Builder $query): Builder => $query->whereDate('occurred_at', '<=', (string) $until)
            );
    }

    private function rate(int $numerator, int $denominator): float
    {
        if ($denominator === 0) {
            return 0.0;
        }

        return round(($numerator / $denominator) * 100, 2);
    }

    /**
     * @return array{string|null, string|null}
     */
    private function resolveBounds(?string $from, ?string $until): array
    {
        if (filled($from) || filled($until)) {
            return [$from, $until];
        }

        $windowDays = max(1, (int) config('signals.reporting.funnel.default_window_days', 90));

        return [
            CarbonImmutable::now()->subDays($windowDays)->toDateString(),
            CarbonImmutable::now()->toDateString(),
        ];
    }
}
