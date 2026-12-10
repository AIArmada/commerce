<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\AcquisitionReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use AIArmada\Signals\Support\SignalReportRevenue;
use AIArmada\Signals\Tables\AcquisitionReportTableQuery;
use Closure;
use Illuminate\Database\Eloquent\Builder;

final class AcquisitionReportService implements AcquisitionReportRead, AcquisitionReportTableQuery, ReportInterface
{
    public function type(): string
    {
        return 'acquisition';
    }

    public function name(): string
    {
        return 'Acquisition';
    }

    public function __construct(
        private readonly SignalSegmentReportFilter $segmentReportFilter,
        private readonly ReportConfiguration $configuration,
    ) {}

    /**
     * @return array{attributed_events:int,visitors:int,conversions:int,campaigns:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $attributionModel = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $attributionModel, $savedReportId);
        $query = $this->baseQuery(
            $context['tracked_property_id'],
            $context['from'],
            $context['until'],
            $context['signal_segment_id'],
            $context['attribution_model'],
            $context['conversion_event_name'],
        );
        $totalsQuery = (clone $query)
            ->selectRaw('COUNT(*) as attributed_events')
            ->selectRaw('COUNT(DISTINCT COALESCE(signal_identity_id, signal_session_id, signal_events.id)) as visitors')
            ->selectRaw("SUM(CASE WHEN event_category = 'conversion' THEN 1 ELSE 0 END) as conversions");

        $totals = $context['attribution_model'] === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT
            ? $totalsQuery->selectRaw('COUNT(DISTINCT campaign) as campaigns')->first()
            : $totalsQuery->selectRaw('COUNT(DISTINCT attributed_campaign) as campaigns')->first();

        return [
            'attributed_events' => (int) ($totals->attributed_events ?? 0),
            'visitors' => (int) ($totals->visitors ?? 0),
            'conversions' => (int) ($totals->conversions ?? 0),
            'campaigns' => (int) ($totals->campaigns ?? 0),
            ...SignalReportRevenue::shape($context['tracked_property_id'], SignalReportRevenue::byCurrency(clone $query)),
        ];
    }

    public function tableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $attributionModel = null, ?string $savedReportId = null): Closure
    {
        return fn (): Builder => $this->getTableQuery($trackedPropertyId, $from, $until, $signalSegmentId, $attributionModel, $savedReportId);
    }

    public function campaignSearch(?string $attributionModel = null, ?string $savedReportId = null): Closure
    {
        return fn (Builder $query, string $search): Builder => $this->applyCampaignSearch($query, $search, $attributionModel, $savedReportId);
    }

    /**
     * @param  Builder<SignalEvent>  $query
     * @return Builder<SignalEvent>
     */
    private function applyCampaignSearch(Builder $query, string $search, ?string $attributionModel = null, ?string $savedReportId = null): Builder
    {
        $context = $this->resolveReportContext(null, null, null, null, $attributionModel, $savedReportId);

        if ($context['attribution_model'] === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT) {
            return $query->where('campaign', 'ilike', LikeSearch::contains($search));
        }

        return $query->where('attributed_campaign', 'ilike', LikeSearch::contains($search));
    }

    /**
     * @return Builder<SignalEvent>
     */
    private function getTableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $attributionModel = null, ?string $savedReportId = null): Builder
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $attributionModel, $savedReportId);
        $query = $this->baseQuery(
            $context['tracked_property_id'],
            $context['from'],
            $context['until'],
            $context['signal_segment_id'],
            $context['attribution_model'],
            $context['conversion_event_name'],
        );
        $sourceExpression = $this->dimensionExpression('source', $context['attribution_model']);
        $mediumExpression = $this->dimensionExpression('medium', $context['attribution_model']);
        $campaignExpression = $this->dimensionExpression('campaign', $context['attribution_model']);
        $contentExpression = $this->dimensionExpression('content', $context['attribution_model']);
        $termExpression = $this->dimensionExpression('term', $context['attribution_model']);
        $referrerExpression = $this->dimensionExpression('referrer', $context['attribution_model']);

        $query->select('tracked_property_id')
            ->selectRaw('MIN(CAST(signal_events.id AS text)) as id');

        if ($context['attribution_model'] === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT) {
            $query->selectRaw("COALESCE(source, 'direct') as acquisition_source");
            $query->selectRaw("COALESCE(medium, 'direct') as acquisition_medium");
            $query->selectRaw("COALESCE(campaign, '(none)') as acquisition_campaign");
            $query->selectRaw("COALESCE(content, '(none)') as acquisition_content");
            $query->selectRaw("COALESCE(term, '(none)') as acquisition_term");
            $query->selectRaw("COALESCE(referrer, '(direct)') as acquisition_referrer");
        } else {
            $query->selectRaw("COALESCE(attributed_source, 'direct') as acquisition_source");
            $query->selectRaw("COALESCE(attributed_medium, 'direct') as acquisition_medium");
            $query->selectRaw("COALESCE(attributed_campaign, '(none)') as acquisition_campaign");
            $query->selectRaw("COALESCE(attributed_content, '(none)') as acquisition_content");
            $query->selectRaw("COALESCE(attributed_term, '(none)') as acquisition_term");
            $query->selectRaw("COALESCE(attributed_referrer, '(direct)') as acquisition_referrer");
        }

        return $query
            ->selectRaw('COUNT(*) as events')
            ->selectRaw('COUNT(DISTINCT COALESCE(signal_identity_id, signal_session_id, signal_events.id)) as visitors')
            ->selectRaw("SUM(CASE WHEN event_category = 'conversion' THEN 1 ELSE 0 END) as conversions")
            ->selectRaw("SUM(CASE WHEN UPPER(signal_events.currency) = COALESCE((SELECT UPPER(signal_tracked_properties.currency) FROM signal_tracked_properties WHERE signal_tracked_properties.id = signal_events.tracked_property_id), '') THEN signal_events.revenue_minor ELSE 0 END) as revenue_minor")
            ->selectRaw('MAX(occurred_at) as last_seen_at')
            ->with('trackedProperty')
            ->groupBy('tracked_property_id')
            ->groupBy($sourceExpression)
            ->groupBy($mediumExpression)
            ->groupBy($campaignExpression)
            ->groupBy($contentExpression)
            ->groupBy($termExpression)
            ->groupBy($referrerExpression);
    }

    /**
     * @return Builder<SignalEvent>
     */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, string $attributionModel, string $conversionEventName): Builder
    {
        $query = SignalEvent::query();

        if ($attributionModel !== SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT) {
            $query = $this->withAttributionDimensions($query, $trackedPropertyId, $until, $attributionModel);
        }

        return $this->segmentReportFilter->applyToEventQuery($query, $signalSegmentId)
            ->when(
                $attributionModel !== SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT,
                fn (Builder $query): Builder => $query->where('event_name', $conversionEventName)
            )
            ->where(function (Builder $query): void {
                $query
                    ->whereNotNull('source')
                    ->orWhereNotNull('medium')
                    ->orWhereNotNull('campaign')
                    ->orWhereNotNull('content')
                    ->orWhereNotNull('term')
                    ->orWhereNotNull('referrer')
                    ->orWhere('event_category', 'page_view');
            })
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

    /**
     * @param  Builder<SignalEvent>  $query
     * @return Builder<SignalEvent>
     */
    private function withAttributionDimensions(Builder $query, ?string $trackedPropertyId, ?string $until, string $attributionModel): Builder
    {
        if ($attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH) {
            $history = SignalEvent::query()
                ->when(filled($trackedPropertyId), fn (Builder $history): Builder => $history->where('tracked_property_id', $trackedPropertyId))
                ->when(filled($until), fn (Builder $history): Builder => $history->whereDate('occurred_at', '<=', (string) $until))
                ->select('id')
                ->selectRaw('CASE WHEN MIN(CASE WHEN source IS NOT NULL THEN occurred_at END) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id)) <= occurred_at THEN FIRST_VALUE(source) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY CASE WHEN source IS NULL THEN 1 ELSE 0 END, occurred_at, id) END as attributed_source')
                ->selectRaw('CASE WHEN MIN(CASE WHEN medium IS NOT NULL THEN occurred_at END) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id)) <= occurred_at THEN FIRST_VALUE(medium) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY CASE WHEN medium IS NULL THEN 1 ELSE 0 END, occurred_at, id) END as attributed_medium')
                ->selectRaw('CASE WHEN MIN(CASE WHEN campaign IS NOT NULL THEN occurred_at END) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id)) <= occurred_at THEN FIRST_VALUE(campaign) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY CASE WHEN campaign IS NULL THEN 1 ELSE 0 END, occurred_at, id) END as attributed_campaign')
                ->selectRaw('CASE WHEN MIN(CASE WHEN content IS NOT NULL THEN occurred_at END) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id)) <= occurred_at THEN FIRST_VALUE(content) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY CASE WHEN content IS NULL THEN 1 ELSE 0 END, occurred_at, id) END as attributed_content')
                ->selectRaw('CASE WHEN MIN(CASE WHEN term IS NOT NULL THEN occurred_at END) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id)) <= occurred_at THEN FIRST_VALUE(term) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY CASE WHEN term IS NULL THEN 1 ELSE 0 END, occurred_at, id) END as attributed_term')
                ->selectRaw('CASE WHEN MIN(CASE WHEN referrer IS NOT NULL THEN occurred_at END) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id)) <= occurred_at THEN FIRST_VALUE(referrer) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY CASE WHEN referrer IS NULL THEN 1 ELSE 0 END, occurred_at, id) END as attributed_referrer');

            return $query->joinSub($history, 'attribution_history', 'attribution_history.id', '=', 'signal_events.id');
        }

        $history = SignalEvent::query()
            ->when(filled($trackedPropertyId), fn (Builder $history): Builder => $history->where('tracked_property_id', $trackedPropertyId))
            ->when(filled($until), fn (Builder $history): Builder => $history->whereDate('occurred_at', '<=', (string) $until))
            ->select(['id', 'tracked_property_id', 'owner_type', 'owner_id', 'signal_identity_id', 'signal_session_id', 'occurred_at', 'source', 'medium', 'campaign', 'content', 'term', 'referrer'])
            ->selectRaw('COUNT(source) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY occurred_at RANGE BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as touch_group_source')
            ->selectRaw('COUNT(medium) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY occurred_at RANGE BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as touch_group_medium')
            ->selectRaw('COUNT(campaign) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY occurred_at RANGE BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as touch_group_campaign')
            ->selectRaw('COUNT(content) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY occurred_at RANGE BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as touch_group_content')
            ->selectRaw('COUNT(term) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY occurred_at RANGE BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as touch_group_term')
            ->selectRaw('COUNT(referrer) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id) ORDER BY occurred_at RANGE BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as touch_group_referrer');

        $attributed = (new SignalEvent)->getConnection()->query()
            ->fromSub($history, 'attribution_history')
            ->select('attribution_history.id')
            ->selectRaw('FIRST_VALUE(source) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id), touch_group_source ORDER BY CASE WHEN source IS NULL THEN 1 ELSE 0 END, occurred_at DESC, id DESC) as attributed_source')
            ->selectRaw('FIRST_VALUE(medium) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id), touch_group_medium ORDER BY CASE WHEN medium IS NULL THEN 1 ELSE 0 END, occurred_at DESC, id DESC) as attributed_medium')
            ->selectRaw('FIRST_VALUE(campaign) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id), touch_group_campaign ORDER BY CASE WHEN campaign IS NULL THEN 1 ELSE 0 END, occurred_at DESC, id DESC) as attributed_campaign')
            ->selectRaw('FIRST_VALUE(content) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id), touch_group_content ORDER BY CASE WHEN content IS NULL THEN 1 ELSE 0 END, occurred_at DESC, id DESC) as attributed_content')
            ->selectRaw('FIRST_VALUE(term) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id), touch_group_term ORDER BY CASE WHEN term IS NULL THEN 1 ELSE 0 END, occurred_at DESC, id DESC) as attributed_term')
            ->selectRaw('FIRST_VALUE(referrer) OVER (PARTITION BY tracked_property_id, owner_type, owner_id, COALESCE(signal_identity_id, signal_session_id, id), touch_group_referrer ORDER BY CASE WHEN referrer IS NULL THEN 1 ELSE 0 END, occurred_at DESC, id DESC) as attributed_referrer');

        return $query->joinSub($attributed, 'attribution_history', 'attribution_history.id', '=', 'signal_events.id');
    }

    private function dimensionExpression(string $field, string $attributionModel): string
    {
        return $attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT
            ? $field
            : 'attributed_' . $field;
    }

    /**
     * @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,attribution_model:string,conversion_event_name:string}
     */
    private function resolveReportContext(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $attributionModel, ?string $savedReportId): array
    {
        $savedReport = $this->configuration->savedReport('acquisition', $savedReportId);
        $filters = $savedReport->filters ?? [];
        $settings = $savedReport->settings ?? [];

        return [
            'tracked_property_id' => $trackedPropertyId ?? $savedReport?->trackedPropertyId,
            'from' => $from ?? ($filters['date_from'] ?? null),
            'until' => $until ?? ($filters['date_to'] ?? null),
            'signal_segment_id' => $signalSegmentId ?? $savedReport?->segmentId,
            'attribution_model' => filled($attributionModel)
                ? $attributionModel
                : SavedSignalReportDefinition::attributionModel($settings),
            'conversion_event_name' => SavedSignalReportDefinition::conversionEventName($settings),
        ];
    }
}
