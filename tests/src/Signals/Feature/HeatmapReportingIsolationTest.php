<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Ingestion\Api\EventMetric;
use AIArmada\Signals\Features\Ingestion\Api\EventMetricQuery;
use AIArmada\Signals\Features\Ingestion\Api\LiveActivityReportRead;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Extensions\EventExplorerReport;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('keeps canonical experience events out of generic rollups, dashboards, reports, alerts, segments and explorer timetables', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Reporting isolation', 'slug' => 'reporting-isolation', 'currency' => 'MYR', 'timezone' => 'UTC']);
    $now = CarbonImmutable::parse('2026-03-11T12:00:00Z');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'report-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    $consent = SignalConsent::query()->where('tracked_property_id', $property->id)->sole();
    $identity = SignalIdentity::query()->create(['tracked_property_id' => $property->id, 'consent_id' => $consent->id, 'anonymous_id' => 'report-visitor', 'first_seen_at' => $now, 'last_seen_at' => $now]);
    $session = SignalSession::query()->create(['tracked_property_id' => $property->id, 'consent_id' => $consent->id, 'signal_identity_id' => $identity->id, 'session_identifier' => 'report-session', 'started_at' => $now]);

    SignalEvent::query()->create([
        'tracked_property_id' => $property->id, 'consent_id' => $consent->id, 'signal_identity_id' => $identity->id, 'signal_session_id' => $session->id,
        'event_name' => 'page_view', 'event_category' => 'page_view', 'occurred_at' => $now, 'path' => '/',
    ]);
    SignalEvent::query()->create([
        'tracked_property_id' => $property->id, 'consent_id' => $consent->id, 'signal_identity_id' => $identity->id, 'signal_session_id' => $session->id,
        'event_name' => 'custom.convert', 'event_category' => 'conversion', 'occurred_at' => $now, 'path' => '/', 'revenue_minor' => 500,
    ]);

    foreach (['custom.engagement.heatmap.point', 'custom.engagement.heatmap.reach'] as $name) {
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id, 'signal_identity_id' => $identity->id, 'signal_session_id' => $session->id,
            'event_name' => $name, 'event_category' => 'conversion', 'occurred_at' => $now, 'path' => '/',
            'revenue_minor' => 99999,
            'properties' => ['page_version' => 'home-v1', 'viewport_bucket' => 'desktop'],
        ]);
    }

    $date = $now->toDateString();
    $telemetry = app(TelemetryRead::class)->counts($property->id, $now, $now);
    expect($telemetry)->toBe(['tracked_properties' => 1, 'identities' => 1, 'visitors' => 1, 'converted_visitors' => 1]);

    $daily = app(DailyTelemetryRead::class)->forProperty($now->startOfDay(), $property->id);
    expect($daily->events)->toBe(2)
        ->and($daily->pageViews)->toBe(1)
        ->and($daily->conversions)->toBe(1)
        ->and($daily->revenueMinor)->toBe(500);

    $aggregator = app(AggregateDailyMetrics::class);
    $aggregated = $aggregator->aggregateForDate($now->startOfDay(), $property->id);
    expect($aggregated->events)->toBe(2)
        ->and($aggregated->conversions)->toBe(1)
        ->and($aggregated->revenue_minor)->toBe(500)
        ->and(SignalDailyMetric::query()->where('tracked_property_id', $property->id)->where('date', $date)->firstOrFail()->events)->toBe(2);

    $analytics = app(AnalyticsRead::class)->query(new AnalyticsQuery($date, $date, propertyId: $property->id, dimensions: ['event_name']));
    $names = array_map(static fn (array $row): string => (string) $row['dimensions']['event_name'], $analytics['rows']);
    sort($names, SORT_STRING);
    expect($names)->toBe(['custom.convert', 'page_view'])
        ->and(app(AnalyticsRead::class)->query(new AnalyticsQuery($date, $date, propertyId: $property->id, eventNames: ['custom.engagement.heatmap.point'], metric: 'sum', field: 'revenue_minor'))['rows'][0]['value'])->toBeNull();

    $filter = app(SignalSegmentReportFilter::class);
    $metricUntil = $now->addMinute();
    expect($filter->applyToEventQuery(SignalEvent::query(), null)->pluck('event_name')->all())->toBe(['page_view', 'custom.convert'])
        ->and(app(EventMetricQuery::class)->value(new EventMetric('event_count', $property->id, 600, ['event_names' => ['custom.engagement.heatmap.point', 'custom.engagement.heatmap.reach']], null, $metricUntil)))->toBe(0.0)
        ->and(app(EventMetricQuery::class)->value(new EventMetric('event_count', $property->id, 600, [], null, $metricUntil)))->toBe(2.0);

    $live = app(LiveActivityReportRead::class)->summary($property->id, $date, $date);
    expect($live['events'])->toBe(2)
        ->and($live['page_views'])->toBe(1)
        ->and($live['conversions'])->toBe(1)
        ->and($live['revenue_minor'] ?? 0)->toBe(500);

    $explorer = app(EventExplorerReport::class)->summary($property->id, $date, $date);
    $explorerNames = array_map(static fn (array $row): string => (string) $row['dimensions']['event_name'], $explorer['rows']);
    expect($explorerNames)->not->toContain('custom.engagement.heatmap.point')
        ->and($explorerNames)->not->toContain('custom.engagement.heatmap.reach');

    expect(fn () => AnalyticsQuery::fromSettings($date, $date, $property->id, null, ['metric' => 'count', 'dimensions' => ['page_version']]))
        ->toThrow(InvalidArgumentException::class);
    expect($token)->toBeString();
});
