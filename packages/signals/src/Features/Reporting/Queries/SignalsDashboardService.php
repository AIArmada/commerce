<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Queries;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Alerts\Api\AlertSummary;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Support\SignalCurrency;
use AIArmada\Signals\Support\SignalReportRevenue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

final class SignalsDashboardService implements DashboardRead
{
    public function __construct(
        private readonly ReportRegistry $reportRegistry,
        private readonly AlertSummary $alertSummary,
        private readonly TelemetryRead $telemetry,
    ) {}

    /**
     * @return array{tracked_properties:int,identities:int,visitors:int,sessions:int,bounced_sessions:int,page_views:int,screen_views:int,events:int,conversions:int,active_alert_rules:int,unread_alerts:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?CarbonImmutable $startAt = null, ?CarbonImmutable $endAt = null): array
    {
        return $this->withResolvedOwnerOrExplicitGlobal(function () use ($trackedPropertyId, $startAt, $endAt): array {
            $propertyCurrency = $trackedPropertyId === null ? null : $this->telemetry->requirePropertyCurrency($trackedPropertyId);

            [$startAt, $endAt] = $this->resolvePeriod($startAt, $endAt);

            $dailyMetrics = SignalDailyMetric::query()->whereBetween('date', [$startAt->toDateString(), $endAt->toDateString()]);

            if ($trackedPropertyId !== null) {
                $dailyMetrics->where('tracked_property_id', $trackedPropertyId);
            }

            $query = $dailyMetrics
                ->selectRaw('UPPER(currency) as currency')
                ->selectRaw('COALESCE(SUM(sessions), 0) as sessions')
                ->selectRaw('COALESCE(SUM(bounced_sessions), 0) as bounced_sessions')
                ->selectRaw('COALESCE(SUM(page_views), 0) as page_views')
                ->selectRaw('COALESCE(SUM(screen_views), 0) as screen_views')
                ->selectRaw('COALESCE(SUM(events), 0) as events')
                ->selectRaw('COALESCE(SUM(conversions), 0) as conversions')
                ->selectRaw('COALESCE(SUM(revenue_minor), 0) as revenue_minor')
                ->groupByRaw('UPPER(currency)')
                ->toBase();

            $snapshot = function () use ($query, $trackedPropertyId, $startAt, $endAt, $propertyCurrency): array {
                $rows = $query->get()->all();

                $sessions = 0;
                $bouncedSessions = 0;
                $pageViews = 0;
                $screenViews = 0;
                $events = 0;
                $conversions = 0;

                foreach ($rows as $row) {
                    $sessions += (int) $row->sessions;
                    $bouncedSessions += (int) $row->bounced_sessions;
                    $pageViews += (int) $row->page_views;
                    $screenViews += (int) $row->screen_views;
                    $events += (int) $row->events;
                    $conversions += (int) $row->conversions;
                }

                return [
                    ...$this->telemetry->counts($trackedPropertyId, $startAt, $endAt),
                    'sessions' => $sessions,
                    'bounced_sessions' => $bouncedSessions,
                    'page_views' => $pageViews,
                    'screen_views' => $screenViews,
                    'events' => $events,
                    'conversions' => $conversions,
                    ...$this->alertSummary->counts($trackedPropertyId),
                    ...SignalReportRevenue::shape(
                        $trackedPropertyId,
                        SignalReportRevenue::fromCurrencyRows($rows),
                        $propertyCurrency,
                    ),
                ];
            };

            $connection = $query->getConnection();

            if (! $connection instanceof Connection || $connection->transactionLevel() > 0) {
                return $snapshot();
            }

            $key = hash('sha256', serialize([
                $connection->getName(),
                $connection->getDatabaseName(),
                $connection->getTablePrefix(),
                $query->toSql(),
                $query->getBindings(),
                $trackedPropertyId,
                $startAt->toIso8601String(),
                $endAt->toIso8601String(),
                $propertyCurrency,
            ]));

            return OwnerCache::remember(OwnerContext::resolve(), 'signals.dashboard.summary.' . $key, 60, $snapshot);
        });
    }

    /**
     * @return list<array{date:string,visitors:int,sessions:int,bounced_sessions:int,page_views:int,screen_views:int,events:int,conversions:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>
     */
    public function trend(?string $trackedPropertyId = null, ?CarbonImmutable $startAt = null, ?CarbonImmutable $endAt = null): array
    {
        return $this->withResolvedOwnerOrExplicitGlobal(function () use ($trackedPropertyId, $startAt, $endAt): array {
            $propertyCurrency = $trackedPropertyId === null ? null : $this->telemetry->requirePropertyCurrency($trackedPropertyId);

            [$startAt, $endAt] = $this->resolvePeriod($startAt, $endAt);

            $query = SignalDailyMetric::query()
                ->whereBetween('date', [$startAt->toDateString(), $endAt->toDateString()])
                ->selectRaw('date as period')
                ->selectRaw('UPPER(currency) as currency')
                ->selectRaw('SUM(unique_visitors) as visitors')
                ->selectRaw('SUM(sessions) as sessions')
                ->selectRaw('SUM(bounced_sessions) as bounced_sessions')
                ->selectRaw('SUM(page_views) as page_views')
                ->selectRaw('SUM(screen_views) as screen_views')
                ->selectRaw('SUM(events) as events')
                ->selectRaw('SUM(conversions) as conversions')
                ->selectRaw('COALESCE(SUM(revenue_minor), 0) as revenue_minor')
                ->groupBy('date')
                ->groupByRaw('UPPER(currency)')
                ->orderBy('date');

            if ($trackedPropertyId !== null) {
                $query->where('tracked_property_id', $trackedPropertyId);
            }

            $baseQuery = $query->toBase();
            $rows = OwnerCache::rememberQuery(
                OwnerContext::resolve(),
                'signals.dashboard.trend',
                60,
                $baseQuery,
                fn (): array => $baseQuery->get()->all(),
            );

            $periods = [];

            foreach ($rows as $row) {
                $period = (string) $row->period;
                $periods[$period] ??= ['visitors' => 0, 'sessions' => 0, 'bounced_sessions' => 0, 'page_views' => 0, 'screen_views' => 0, 'events' => 0, 'conversions' => 0, 'revenue' => []];
                $periods[$period]['visitors'] += (int) $row->visitors;
                $periods[$period]['sessions'] += (int) $row->sessions;
                $periods[$period]['bounced_sessions'] += (int) $row->bounced_sessions;
                $periods[$period]['page_views'] += (int) $row->page_views;
                $periods[$period]['screen_views'] += (int) $row->screen_views;
                $periods[$period]['events'] += (int) $row->events;
                $periods[$period]['conversions'] += (int) $row->conversions;
                $currency = SignalCurrency::normalize($row->currency);

                if ($currency !== null) {
                    $periods[$period]['revenue'][$currency] = ($periods[$period]['revenue'][$currency] ?? 0)
                        + (int) $row->revenue_minor;
                }
            }

            $result = [];

            foreach ($periods as $period => $totals) {
                ksort($totals['revenue']);
                $result[] = [
                    'date' => $period,
                    'visitors' => $totals['visitors'],
                    'sessions' => $totals['sessions'],
                    'bounced_sessions' => $totals['bounced_sessions'],
                    'page_views' => $totals['page_views'],
                    'screen_views' => $totals['screen_views'],
                    'events' => $totals['events'],
                    'conversions' => $totals['conversions'],
                    ...SignalReportRevenue::shape($trackedPropertyId, $totals['revenue'], $propertyCurrency),
                ];
            }

            return $result;
        });
    }

    /** @return array<string, string> */
    public function availableReports(): array
    {
        return $this->reportRegistry->options();
    }

    /** @return array<string, mixed> */
    public function report(string $type, ?string $trackedPropertyId = null, ?string $from = null, ?string $until = null): array
    {
        return $this->withResolvedOwnerOrExplicitGlobal(function () use ($type, $trackedPropertyId, $from, $until): array {
            if ($trackedPropertyId !== null) {
                $this->telemetry->requirePropertyCurrency($trackedPropertyId);
            }

            return $this->reportRegistry->get($type)->summary($trackedPropertyId, $from, $until);
        });
    }

    private function withResolvedOwnerOrExplicitGlobal(callable $callback): mixed
    {
        OwnerContext::assertResolvedOrExplicitGlobal(
            OwnerContext::resolve(),
            'Signals dashboard requires an owner context or explicit global context.',
        );

        return $callback();
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function resolvePeriod(?CarbonImmutable $startAt, ?CarbonImmutable $endAt): array
    {
        $resolvedEndAt = $endAt ?? CarbonImmutable::now()->endOfDay();
        $resolvedStartAt = $startAt ?? $resolvedEndAt->subDays(29)->startOfDay();

        return [$resolvedStartAt, $resolvedEndAt];
    }
}
