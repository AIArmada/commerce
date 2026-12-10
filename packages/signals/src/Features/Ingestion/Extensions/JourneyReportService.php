<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Extensions;

use AIArmada\Signals\Contracts\ReportInterface;
use AIArmada\Signals\Features\Ingestion\Api\JourneyReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use AIArmada\Signals\Tables\JourneyReportTableQuery;
use Closure;
use Illuminate\Database\Eloquent\Builder;

final class JourneyReportService implements JourneyReportRead, JourneyReportTableQuery, ReportInterface
{
    public function type(): string
    {
        return 'journey';
    }

    public function name(): string
    {
        return 'Journey';
    }

    public function __construct(
        private readonly SignalSegmentReportFilter $segmentReportFilter,
        private readonly ReportConfiguration $configuration,
    ) {}

    /**
     * @return array{sessions:int,unique_entry_paths:int,unique_exit_paths:int,bounced_sessions:int,avg_duration_seconds:float}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): array
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
        $query = $this->baseQuery($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id']);

        return [
            'sessions' => (int) (clone $query)->count(),
            'unique_entry_paths' => (int) (clone $query)
                ->whereNotNull('entry_path')
                ->distinct('entry_path')
                ->count('entry_path'),
            'unique_exit_paths' => (int) (clone $query)
                ->whereNotNull('exit_path')
                ->distinct('exit_path')
                ->count('exit_path'),
            'bounced_sessions' => (int) (clone $query)->whereNotNull('bounced_at')->count(),
            'avg_duration_seconds' => round((float) (((clone $query)->avg('duration_milliseconds') ?? 0) / 1000), 2),
        ];
    }

    public function tableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): Closure
    {
        return fn (): Builder => $this->getTableQuery($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
    }

    /**
     * @return Builder<SignalSession>
     */
    private function getTableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): Builder
    {
        $context = $this->resolveReportContext($trackedPropertyId, $from, $until, $signalSegmentId, $savedReportId);
        $dimension = $context['breakdown_dimension'];

        $query = $this->baseQuery($context['tracked_property_id'], $context['from'], $context['until'], $context['signal_segment_id'])
            ->select('tracked_property_id')
            ->selectRaw('MIN(CAST(id AS text)) as id')
            ->selectRaw('MIN(entry_path) as journey_entry_path')
            ->selectRaw('MIN(exit_path) as journey_exit_path')
            ->selectRaw('? as journey_breakdown_label', [$this->getBreakdownLabel($savedReportId)])
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('COUNT(bounced_at) as bounced_sessions')
            ->selectRaw('AVG(duration_milliseconds) / 1000 as avg_duration_seconds')
            ->selectRaw('MAX(started_at) as last_started_at')
            ->with('trackedProperty')
            ->groupBy('tracked_property_id');

        return match ($dimension) {
            'entry_path' => $query->selectRaw("COALESCE(entry_path, '(unknown)') as journey_breakdown_value")->groupBy('entry_path'),
            'exit_path' => $query->selectRaw("COALESCE(exit_path, '(unknown)') as journey_breakdown_value")->groupBy('exit_path'),
            'country' => $query->selectRaw("COALESCE(country_code, '(unknown)') as journey_breakdown_value")->groupBy('country_code'),
            'device_type' => $query->selectRaw("COALESCE(device_type, '(unknown)') as journey_breakdown_value")->groupBy('device_type'),
            'browser' => $query->selectRaw("COALESCE(browser, '(unknown)') as journey_breakdown_value")->groupBy('browser'),
            'os' => $query->selectRaw("COALESCE(os, '(unknown)') as journey_breakdown_value")->groupBy('os'),
            'utm_source' => $query->selectRaw("COALESCE(utm_source, 'direct') as journey_breakdown_value")->groupBy('utm_source'),
            'utm_medium' => $query->selectRaw("COALESCE(utm_medium, 'direct') as journey_breakdown_value")->groupBy('utm_medium'),
            'utm_campaign' => $query->selectRaw("COALESCE(utm_campaign, '(none)') as journey_breakdown_value")->groupBy('utm_campaign'),
            default => $query->selectRaw("COALESCE(entry_path, '(unknown)') as journey_breakdown_value")->groupBy('entry_path', 'exit_path'),
        };
    }

    public function getBreakdownLabel(?string $savedReportId = null): string
    {
        $savedReport = $this->configuration->savedReport('journeys', $savedReportId);
        $dimension = SavedSignalReportDefinition::journeyBreakdownDimension($savedReport?->settings);

        return SavedSignalReportDefinition::journeyBreakdownDimensionOptions()[$dimension] ?? 'Path Pair';
    }

    /**
     * @return Builder<SignalSession>
     */
    private function baseQuery(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId): Builder
    {
        return $this->segmentReportFilter->applyToSessionQuery(SignalSession::query(), $signalSegmentId)
            ->when(
                filled($trackedPropertyId),
                fn (Builder $query): Builder => $query->where('tracked_property_id', $trackedPropertyId)
            )
            ->when(
                filled($from),
                fn (Builder $query): Builder => $query->whereDate('started_at', '>=', (string) $from)
            )
            ->when(
                filled($until),
                fn (Builder $query): Builder => $query->whereDate('started_at', '<=', (string) $until)
            );
    }

    /**
     * @return array{tracked_property_id:string|null,from:string|null,until:string|null,signal_segment_id:string|null,breakdown_dimension:string}
     */
    private function resolveReportContext(?string $trackedPropertyId, ?string $from, ?string $until, ?string $signalSegmentId, ?string $savedReportId): array
    {
        $savedReport = $this->configuration->savedReport('journeys', $savedReportId);
        $filters = $savedReport->filters ?? [];
        $settings = $savedReport->settings ?? [];

        return [
            'tracked_property_id' => $trackedPropertyId ?? $savedReport?->trackedPropertyId,
            'from' => $from ?? ($filters['date_from'] ?? null),
            'until' => $until ?? ($filters['date_to'] ?? null),
            'signal_segment_id' => $signalSegmentId ?? $savedReport?->segmentId,
            'breakdown_dimension' => SavedSignalReportDefinition::journeyBreakdownDimension($settings),
        ];
    }
}
