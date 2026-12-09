<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\AcquisitionReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Queries\ReportActor;
use AIArmada\Signals\Features\Ingestion\Queries\ReportDateRange;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use AIArmada\Signals\Support\SignalReportRevenue;
use Illuminate\Database\Eloquent\Builder;

final class AcquisitionReportService implements AcquisitionReportRead, ReportInterface
{
    private const array DIMENSIONS = ['source', 'medium', 'campaign', 'content', 'term', 'referrer'];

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
            $context['lookback_days'],
        );
        $campaignExpression = $this->dimensionExpression('campaign', $context['attribution_model']);

        $totals = (clone $query)->toBase()
            ->selectRaw('COUNT(*) as attributed_events')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')) as visitors')
            ->selectRaw("SUM(CASE WHEN event_category = 'conversion' THEN 1 ELSE 0 END) as conversions")
            ->addSelect(new IdentifierExpression('COUNT(DISTINCT %s) as campaigns', [$campaignExpression]))
            ->first();

        return [
            'attributed_events' => (int) ($totals->attributed_events ?? 0),
            'visitors' => (int) ($totals->visitors ?? 0),
            'conversions' => (int) ($totals->conversions ?? 0),
            'campaigns' => (int) ($totals->campaigns ?? 0),
            ...SignalReportRevenue::shape($context['tracked_property_id'], SignalReportRevenue::byCurrency(clone $query)),
        ];
    }

    /**
     * @param  Builder<SignalEvent>  $query
     * @return Builder<SignalEvent>
     */
    public function applyCampaignSearch(Builder $query, string $search, ?string $attributionModel = null, ?string $savedReportId = null): Builder
    {
        $context = $this->resolveReportContext(null, null, null, null, $attributionModel, $savedReportId);
        $expression = $this->dimensionExpression('campaign', $context['attribution_model']);

        return $query->whereRaw(
            new IdentifierExpression('(%s) ILIKE ? ' . LikeSearch::escapeClause(), [$expression]),
            [LikeSearch::contains($search)],
        );
    }

    /**
     * @return Builder<SignalEvent>
     */
    public function getTableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $attributionModel = null, ?string $savedReportId = null): Builder
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $attributionModel, $savedReportId);
        $query = $this->baseQuery(
            $context['tracked_property_id'],
            $context['from'],
            $context['until'],
            $context['signal_segment_id'],
            $context['attribution_model'],
            $context['conversion_event_name'],
            $context['lookback_days'],
        );
        $sourceExpression = $this->dimensionExpression('source', $context['attribution_model']);
        $mediumExpression = $this->dimensionExpression('medium', $context['attribution_model']);
        $campaignExpression = $this->dimensionExpression('campaign', $context['attribution_model']);
        $contentExpression = $this->dimensionExpression('content', $context['attribution_model']);
        $termExpression = $this->dimensionExpression('term', $context['attribution_model']);
        $referrerExpression = $this->dimensionExpression('referrer', $context['attribution_model']);

        return $query
            ->select('tracked_property_id')
            ->selectRaw('MIN(CAST(id AS text)) as id')
            ->addSelect(new IdentifierExpression("COALESCE(%s, 'direct') as acquisition_source", [$sourceExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, 'direct') as acquisition_medium", [$mediumExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(none)') as acquisition_campaign", [$campaignExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(none)') as acquisition_content", [$contentExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(none)') as acquisition_term", [$termExpression]))
            ->addSelect(new IdentifierExpression("COALESCE(%s, '(direct)') as acquisition_referrer", [$referrerExpression]))
            ->selectRaw('COUNT(*) as events')
            ->selectRaw('COUNT(DISTINCT (' . ReportActor::EVENT_KEY . ')) as visitors')
            ->selectRaw("SUM(CASE WHEN event_category = 'conversion' THEN 1 ELSE 0 END) as conversions")
            ->addSelect(new IdentifierExpression('%s as revenue_minor', [SignalReportRevenue::conditionalRevenueExpression()]))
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
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, string $attributionModel, string $conversionEventName, int $lookbackDays): Builder
    {
        $query = SignalEvent::query();

        if ($attributionModel !== SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT) {
            $query = $this->withAttributionDimensions($query, $trackedPropertyId, $from, $until, $attributionModel, $conversionEventName, $lookbackDays);
        }

        return $this->segmentReportFilter->applyToEventQuery($query, $signalSegmentId)
            ->when(
                $attributionModel !== SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT,
                fn (Builder $query): Builder => $query->where('event_name', $conversionEventName)
            )
            ->when($attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT, fn (Builder $query): Builder => $query->where(function (Builder $query): void {
                $query
                    ->whereNotNull('source')
                    ->orWhereNotNull('medium')
                    ->orWhereNotNull('campaign')
                    ->orWhereNotNull('content')
                    ->orWhereNotNull('term')
                    ->orWhereNotNull('referrer')
                    ->orWhereIn('event_category', ['page_view', 'screen_view']);
            }))
            ->when(
                filled($trackedPropertyId),
                fn (Builder $query): Builder => $query->where('tracked_property_id', $trackedPropertyId)
            )
            ->when(
                filled($from) || filled($until),
                fn (Builder $query): Builder => ReportDateRange::apply($query, 'occurred_at', $from, $until)
            );
    }

    /**
     * @param  Builder<SignalEvent>  $query
     * @return Builder<SignalEvent>
     */
    private function withAttributionDimensions(Builder $query, ?string $trackedPropertyId, ?string $from, ?string $until, string $attributionModel, string $conversionEventName, int $lookbackDays): Builder
    {
        $table = $query->getModel()->getTable();
        $outcomes = SignalEvent::query()->where('event_name', $conversionEventName)
            ->when(filled($trackedPropertyId), fn (Builder $history): Builder => $history->where('tracked_property_id', $trackedPropertyId))
            ->when(filled($from) || filled($until), fn (Builder $history): Builder => ReportDateRange::apply($history, 'occurred_at', $from, $until))
            ->select($table . '.*')
            ->toBase();

        $direction = $attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH ? 'asc' : 'desc';
        $touch = SignalEvent::query()->select(['id', ...self::DIMENSIONS])
            ->whereColumn('tracked_property_id', 'outcome.tracked_property_id')
            ->whereRaw('owner_type IS NOT DISTINCT FROM outcome.owner_type')
            ->whereRaw('owner_id IS NOT DISTINCT FROM outcome.owner_id')
            ->whereRaw('consent_id IS NOT DISTINCT FROM outcome.consent_id')
            ->where(fn (Builder $actor): Builder => $actor->whereColumn('signal_identity_id', 'outcome.signal_identity_id')
                ->orWhere(fn (Builder $session): Builder => $session->whereNull('signal_identity_id')
                    ->whereNull('outcome.signal_identity_id')->whereColumn('signal_session_id', 'outcome.signal_session_id')))
            ->whereIn('event_category', ['page_view', 'screen_view'])
            ->whereRaw("(occurred_at, id) < (outcome.occurred_at, outcome.id)")
            ->whereRaw("occurred_at >= outcome.occurred_at - CAST(? AS integer) * INTERVAL '1 day'", [$lookbackDays])
            ->when($attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_LAST_NON_DIRECT, fn (Builder $touch): Builder => $touch->where(function (Builder $nonDirect): void {
                $nonDirect->whereRaw("NULLIF(LOWER(source), 'direct') IS NOT NULL AND source <> ''")
                    ->orWhereRaw("LOWER(medium) NOT IN ('direct', '(none)', 'none', '')")
                    ->orWhereNotNull('campaign')
                    ->orWhereNotNull('referrer');
            }))
            ->orderBy('occurred_at', $direction)
            ->orderBy('id', $direction)
            ->limit(1)
            ->toBase();

        $attributed = $outcomes->newQuery()->fromSub($outcomes, 'outcome')
            ->leftJoinLateral($touch, 'touch')
            ->select('outcome.*');

        foreach (self::DIMENSIONS as $field) {
            $attributed->addSelect(new IdentifierExpression('CASE WHEN touch.id IS NOT NULL THEN %s ELSE %s END AS %s', ['touch.' . $field, 'outcome.' . $field, 'attributed_' . $field]));
        }

        return $query->fromSub($attributed, $table);
    }

    private function dimensionExpression(string $field, string $attributionModel): string
    {
        return $attributionModel === SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT
            ? $field
            : 'attributed_' . $field;
    }

    /**
     * @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,attribution_model:string,conversion_event_name:string,lookback_days:int}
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
                ? SavedSignalReportDefinition::attributionModel(['attribution_model' => $attributionModel])
                : SavedSignalReportDefinition::attributionModel($settings),
            'conversion_event_name' => SavedSignalReportDefinition::conversionEventName($settings),
            'lookback_days' => SavedSignalReportDefinition::attributionLookbackDays($settings),
        ];
    }
}
