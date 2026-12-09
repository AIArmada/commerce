<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\SignalCondition;
use InvalidArgumentException;

final readonly class ReadAnalytics implements AnalyticsRead
{
    public function __construct(private SignalSegmentReportFilter $segments) {}

    public function query(AnalyticsQuery $specification): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Signals analytics requires an owner context or explicit global context.');
        if (! config('signals.features.monetary.enabled', true) && in_array($specification->field, ['revenue_minor', 'refunded_minor', 'net_revenue_minor'], true)) {
            throw new InvalidArgumentException('Monetary reporting is disabled.');
        }

        $property = $specification->propertyId === null ? null : TrackedProperty::query()->forOwner()->whereKey($specification->propertyId)->firstOrFail();
        $query = $this->segments->applyToEventQuery(SignalEvent::query()->forOwner(), $specification->segmentId);

        if ($property !== null) {
            $query->where('tracked_property_id', $property->id);
        }

        $heatmap = in_array('heatmap_cell', $specification->dimensions, true) || in_array('scroll_depth', $specification->dimensions, true);

        if (! $heatmap) {
            $query->whereNotIn('event_name', ['custom.engagement.heatmap_click', 'custom.engagement.heatmap_scroll']);
        }

        if ($specification->eventNames !== []) {
            $query->whereIn('event_name', $specification->eventNames);
        }

        $query = ReportDateRange::apply($query, 'occurred_at', $specification->from, $specification->until);
        $base = SignalCondition::applyToQuery($query, $specification->conditions)->toBase();

        foreach ($specification->dimensions as $index => $dimension) {
            $alias = $index === 0 ? 'dimension_0' : 'dimension_1';

            if ($dimension === 'day') {
                $base->selectRaw('timezone(?, occurred_at)::date AS ' . $alias, [$property?->timezone]);
            } else {
                $base->selectRaw($this->dimension($dimension) . ' AS ' . $alias);
            }

            $base->groupByRaw($index === 0 ? '1' : '2');
        }

        [$expression, $bindings] = $this->metric($specification);
        $base->selectRaw($expression . ' AS metric_value', $bindings);

        if ($heatmap) {
            $base->whereNotNull('signal_identity_id')
                ->whereRaw(in_array('heatmap_cell', $specification->dimensions, true) ? "properties->>'heatmap_cell' IS NOT NULL" : "properties->>'depth_percent' IS NOT NULL")
                ->havingRaw('COUNT(DISTINCT signal_identity_id) >= 5');
        }

        if ($specification->dimensions !== []) {
            if (in_array('day', $specification->dimensions, true)) {
                $base->orderBy($specification->dimensions[0] === 'day' ? 'dimension_0' : 'dimension_1');
            } else {
                $base->orderByRaw('metric_value DESC NULLS LAST');
            }

            $base->orderBy('dimension_0');

            if (count($specification->dimensions) === 2) {
                $base->orderBy('dimension_1');
            }
        }

        $results = $base->limit($specification->limit + 1)->get();
        $rows = [];

        foreach ($results->take($specification->limit) as $result) {
            $dimensions = [];

            foreach ($specification->dimensions as $index => $dimension) {
                $value = $index === 0 ? $result->dimension_0 : $result->dimension_1;
                $dimensions[$dimension] = $value === null ? null : (string) $value;
            }

            $rows[] = ['dimensions' => $dimensions, 'value' => $result->metric_value === null ? null : (string) $result->metric_value];
        }

        return ['rows' => $rows, 'truncated' => $results->count() > $specification->limit, 'currency' => $property?->currency];
    }

    /** @return literal-string */
    private function dimension(string $dimension): string
    {
        return match ($dimension) {
            'event_name' => 'event_name',
            'event_category' => 'event_category',
            'tracked_property_id' => 'tracked_property_id',
            'path' => 'path',
            'source' => 'source',
            'medium' => 'medium',
            'campaign' => 'campaign',
            'currency' => 'currency',
            'heatmap_cell' => "CASE WHEN event_name = 'custom.engagement.heatmap_click' THEN properties->>'heatmap_cell' END",
            'scroll_depth' => "CASE WHEN event_name = 'custom.engagement.heatmap_scroll' THEN properties->>'depth_percent' END",
            'viewport_class' => "properties->>'viewport_class'",
            'page_version' => "properties->>'page_version'",
            'metric_name' => "properties->>'metric_name'",
            'metric_unit' => "properties->>'metric_unit'",
            'client_platform' => "properties->>'client_platform'",
            'app_version' => "properties->>'app_version'",
            'app_build' => "properties->>'app_build'",
            'screen' => "properties->>'screen'",
            default => throw new InvalidArgumentException('Unsupported analytics dimension.'),
        };
    }

    /** @return array{literal-string, list<string|float>} */
    private function metric(AnalyticsQuery $specification): array
    {
        return match ($specification->metric) {
            'count' => ['COUNT(*)', []],
            'visitors' => ['COUNT(DISTINCT (' . ReportActor::EVENT_KEY . '))', []],
            'sessions' => ['COUNT(DISTINCT (tracked_property_id, signal_session_id)) FILTER (WHERE signal_session_id IS NOT NULL)', []],
            'conversions' => ["COUNT(*) FILTER (WHERE event_category = 'conversion')", []],
            'conversion_rate' => ['COALESCE(ROUND(100.0 * ' . ReportActor::CONVERTED_VISITORS . ' / NULLIF(COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')), 0), 2), 0)', []],
            'event_ratio' => ['ROUND(COUNT(*) FILTER (WHERE event_name = ?)::numeric / NULLIF(COUNT(*) FILTER (WHERE event_name = ?), 0), 6)', [$specification->eventNames[0] ?? '', $specification->eventNames[1] ?? '']],
            'distinct' => ['COUNT(DISTINCT ' . $this->dimension($specification->field ?? '') . ')', []],
            default => $this->numericMetric($specification),
        };
    }

    /** @return array{literal-string, list<string|float>} */
    private function numericMetric(AnalyticsQuery $specification): array
    {
        [$expression, $bindings] = match ($specification->field) {
            'active_duration_milliseconds' => ['active_duration_milliseconds', []],
            'revenue_minor' => ['revenue_minor', []],
            'refunded_minor' => ['refunded_minor', []],
            'net_revenue_minor' => ['(revenue_minor - refunded_minor)', []],
            default => $this->propertyExpression($specification->field ?? ''),
        };

        return match ($specification->metric) {
            'sum' => ['SUM(' . $expression . ')', $bindings],
            'avg' => ['AVG(' . $expression . ')', $bindings],
            'min' => ['MIN(' . $expression . ')', $bindings],
            'max' => ['MAX(' . $expression . ')', $bindings],
            'median' => ['PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY ' . $expression . ')', $bindings],
            'percentile' => ['PERCENTILE_CONT(CAST(? AS double precision)) WITHIN GROUP (ORDER BY ' . $expression . ')', [$specification->percentile / 100, ...$bindings]],
            default => throw new InvalidArgumentException('Unsupported analytics metric.'),
        };
    }

    /** @return array{literal-string, list<string>} */
    private function propertyExpression(string $field): array
    {
        $segments = SignalCondition::propertySegments($field);

        if ($segments === null) {
            throw new InvalidArgumentException('Invalid analytics property path.');
        }

        $path = '{' . implode(',', $segments) . '}';

        return ["CASE WHEN jsonb_typeof(properties #> CAST(? AS text[])) = 'number' THEN (properties #>> CAST(? AS text[]))::numeric END", [$path, $path]];
    }
}
