<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Api\EventMetric;
use AIArmada\Signals\Features\Ingestion\Api\EventMetricQuery;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('runs bounded generic PostgreSQL analytics without mixing properties or numeric strings', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Explorer', 'slug' => 'explorer', 'timezone' => 'Asia/Kuala_Lumpur', 'currency' => 'MYR']);
    $other = TrackedProperty::query()->create(['name' => 'Other explorer', 'slug' => 'other-explorer', 'currency' => 'USD']);

    foreach ([$property, $other] as $target) {
        foreach ([10, 20, '999'] as $duration) {
            SignalEvent::query()->create(['consent_basis' => 'anonymous',
                'tracked_property_id' => $target->id,
                'event_name' => 'custom.explorer',
                'event_category' => 'engagement',
                'occurred_at' => '2026-10-01T17:00:00Z',
                'properties' => ['duration' => $duration],
            ]);
        }
    }

    $read = app(AnalyticsRead::class);
    $query = new AnalyticsQuery('2026-10-02', '2026-10-02', propertyId: $property->id, eventNames: ['custom.explorer'], metric: 'median', field: 'properties.duration', dimensions: ['day']);
    $result = $read->query($query);

    expect($result['rows'][0]['dimensions'])->toBe(['day' => '2026-10-02'])
        ->and((float) $result['rows'][0]['value'])->toBe(15.0)
        ->and($result['truncated'])->toBeFalse()
        ->and($result['currency'])->toBe('MYR');

    $result = $read->query(new AnalyticsQuery('2026-10-01', '2026-10-02', dimensions: ['tracked_property_id'], limit: 1));
    expect($result['rows'])->toHaveCount(1)
        ->and($result['truncated'])->toBeTrue();
});

it('reports canonical client classifications without exposing arbitrary origin or transport values', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Client dimensions', 'slug' => 'client-dimensions', 'timezone' => 'UTC']);

    foreach ([
        ['web', 'desktop', 'web'],
        ['mobile', 'mobile', 'api'],
        ['mobile', 'mobile', 'api'],
        ['private-origin', 'private-family', 'private-transport'],
    ] as [$origin, $family, $transport]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'event_name' => 'custom.client',
            'event_category' => 'engagement',
            'occurred_at' => '2026-10-01T10:00:00Z',
            'properties' => ['client_origin' => $origin, 'client_family' => $family, 'client_transport' => $transport],
        ]);
    }

    $read = app(AnalyticsRead::class);
    $query = new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id, dimensions: ['client_origin', 'client_transport']);
    $rows = $read->query($query)['rows'];

    expect($rows)->toHaveCount(3)
        ->and($rows[0])->toBe(['dimensions' => ['client_origin' => 'mobile', 'client_transport' => 'api'], 'value' => '2'])
        ->and($rows)->toContain(['dimensions' => ['client_origin' => 'web', 'client_transport' => 'web'], 'value' => '1'])
        ->and($rows)->toContain(['dimensions' => ['client_origin' => null, 'client_transport' => null], 'value' => '1']);

    $family = $read->query(new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id, dimensions: ['client_family']))['rows'];
    expect($family)->toContain(['dimensions' => ['client_family' => 'mobile'], 'value' => '2'])
        ->and($family)->toContain(['dimensions' => ['client_family' => null], 'value' => '1']);
});

it('rejects arbitrary analytics expressions and ambiguous currency totals', function (): void {
    expect(fn () => new AnalyticsQuery('2026-10-01', '2026-10-02', dimensions: ['id; DROP TABLE signal_events']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AnalyticsQuery('2026-10-01', '2026-10-02', metric: 'sum', field: 'revenue_minor'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AnalyticsQuery('2026-02-30', '2026-10-02'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AnalyticsQuery('2026-10-01', '2026-10-02', metric: 'sum', field: 'properties.x)'))->toThrow(InvalidArgumentException::class);
});

it('round trips explorer definitions through the existing saved report and registry', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Saved explorer', 'slug' => 'saved-explorer', 'currency' => 'MYR']);
    $report = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id, 'name' => 'Events by day', 'slug' => 'events-by-day',
        'report_type' => 'event_explorer', 'settings' => ['metric' => 'count', 'dimensions' => ['day'], 'event_names' => ['custom.explorer']],
    ]);
    $settings = $report->normalizedSettings();

    expect($settings['dimensions'])->toBe(['day'])
        ->and($settings['event_names'])->toBe(['custom.explorer'])
        ->and(app(DashboardRead::class)->availableReports())->toHaveKey('event_explorer')
        ->and(AnalyticsQuery::fromSettings('2026-10-01', '2026-10-02', $property->id, null, $settings)->settings())->toBe($settings);
});

it('calculates an explicit event ratio and equal length previous period without zero division', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Ratio', 'slug' => 'ratio', 'timezone' => 'Asia/Kuala_Lumpur', 'currency' => 'MYR']);

    foreach (['custom.start', 'custom.start', 'custom.finish'] as $name) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id, 'event_name' => $name,
            'event_category' => 'engagement', 'occurred_at' => '2026-10-01T17:00:00Z',
        ]);
    }

    $query = new AnalyticsQuery('2026-10-02', '2026-10-03', propertyId: $property->id, eventNames: ['custom.finish', 'custom.start'], metric: 'event_ratio');
    $read = app(AnalyticsRead::class);
    $previous = $query->previousPeriod();

    expect((float) $read->query($query)['rows'][0]['value'])->toBe(0.5)
        ->and($previous->from)->toBe('2026-09-30')
        ->and($previous->until)->toBe('2026-10-01')
        ->and($read->query($previous)['rows'][0]['value'])->toBeNull()
        ->and(fn () => new AnalyticsQuery('2026-10-02', '2026-10-03', eventNames: ['custom.start'], metric: 'event_ratio'))->toThrow(InvalidArgumentException::class);
});

it('requires a single property and exact heatmap context before grouping clicks or scroll depth', function (): void {
    expect(fn () => new AnalyticsQuery('2026-10-01', '2026-10-02', dimensions: ['heatmap_cell']))
        ->toThrow(InvalidArgumentException::class);

    $property = TrackedProperty::query()->create(['name' => 'Heatmap', 'slug' => 'heatmap', 'currency' => 'MYR']);

    $conditions = [
        ['field' => 'path', 'operator' => 'equals', 'value' => '/catalog'],
        ['field' => 'properties.viewport_class', 'operator' => 'equals', 'value' => 'desktop'],
        ['field' => 'properties.page_version', 'operator' => 'equals', 'value' => 'v1'],
    ];
    $query = new AnalyticsQuery('2026-10-01', '2026-10-02', propertyId: $property->id, eventNames: ['custom.engagement.heatmap_click'], dimensions: ['heatmap_cell'], conditions: $conditions);
    $scroll = new AnalyticsQuery('2026-10-01', '2026-10-02', propertyId: $property->id, eventNames: ['custom.engagement.scroll'], metric: 'sessions', dimensions: ['scroll_depth'], conditions: $conditions);

    expect(app(AnalyticsRead::class)->query($query)['rows'])->toBe([])
        ->and($scroll->eventNames)->toBe(['custom.engagement.scroll'])
        ->and(fn () => new AnalyticsQuery('2026-10-01', '2026-10-02', propertyId: $property->id, eventNames: ['custom.engagement.heatmap_scroll'], metric: 'sessions', dimensions: ['scroll_depth'], conditions: $conditions))->toThrow(InvalidArgumentException::class);
});

it('derives scroll depth from engagement scroll milestones without experience consent and suppresses small cohorts', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Scroll depth', 'slug' => 'scroll-depth', 'timezone' => 'UTC', 'currency' => 'MYR']);
    $now = CarbonImmutable::parse('2026-10-01T10:00:00Z');
    $conditions = [
        ['field' => 'path', 'operator' => 'equals', 'value' => '/catalog'],
        ['field' => 'properties.viewport_class', 'operator' => 'equals', 'value' => 'desktop'],
        ['field' => 'properties.page_version', 'operator' => 'equals', 'value' => 'v1'],
    ];
    $query = new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id, eventNames: ['custom.engagement.scroll'], metric: 'sessions', dimensions: ['scroll_depth'], conditions: $conditions);

    $seed = function (int $index, string $path = '/catalog') use ($property, $now): void {
        $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'anonymous_id' => 'scroll-anon-' . $index, 'first_seen_at' => $now, 'last_seen_at' => $now]);
        $session = SignalSession::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'signal_identity_id' => $identity->id, 'session_identifier' => 'scroll-session-' . $index, 'started_at' => $now]);
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id, 'signal_identity_id' => $identity->id,
            'signal_session_id' => $session->id, 'event_name' => 'custom.engagement.scroll', 'event_category' => 'engagement',
            'occurred_at' => $now, 'path' => $path,
            'properties' => ['depth_percent' => 25, 'viewport_class' => 'desktop', 'page_version' => 'v1'],
        ]);
    };

    for ($index = 1; $index <= 4; $index++) {
        $seed($index);
    }
    $read = app(AnalyticsRead::class);
    expect($read->query($query)['rows'])->toBe([]);

    $seed(5);
    for ($index = 6; $index <= 10; $index++) {
        $seed($index, '/other');
    }

    expect($read->query($query)['rows'])->toBe([['dimensions' => ['scroll_depth' => '25'], 'value' => '5']]);
});

it('enforces monetary configuration at the shared analytics boundary', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Disabled money', 'slug' => 'disabled-money', 'currency' => 'MYR']);
    config()->set('signals.features.monetary.enabled', false);

    expect(fn () => app(AnalyticsRead::class)->query(new AnalyticsQuery('2026-10-01', '2026-10-02', propertyId: $property->id, metric: 'sum', field: 'revenue_minor')))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects raw heatmap dimension counts and unbounded property paths', function (): void {
    expect(fn () => new AnalyticsQuery('2026-10-01', '2026-10-02', metric: 'distinct', field: 'heatmap_cell'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AnalyticsQuery('2026-10-01', '2026-10-02', conditions: [
            ['field' => 'properties.a.b.c.d.e.f.g.h.i', 'operator' => 'equals', 'value' => 'x'],
        ]))->toThrow(InvalidArgumentException::class);
});

it('does not expose heatmap observations through generic numeric or dimension queries', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Private map', 'slug' => 'private-map']);
    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id, 'event_name' => 'custom.engagement.heatmap_click',
        'event_category' => 'engagement', 'occurred_at' => '2026-10-01T10:00:00Z',
        'properties' => ['heatmap_cell' => 34, 'page_version' => 'v1', 'viewport_class' => 'desktop'],
    ]);

    $read = app(AnalyticsRead::class);
    $name = ['custom.engagement.heatmap_click'];

    expect($read->query(new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id, eventNames: $name, metric: 'sum', field: 'properties.heatmap_cell'))['rows'][0]['value'])->toBeNull()
        ->and($read->query(new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id, eventNames: $name, dimensions: ['page_version']))['rows'])->toBe([]);
});

it('separates approximate geography from consented resolved geography and suppresses small groups', function (): void {
    config()->set('signals.features.geolocation.enabled', true);
    config()->set('signals.features.geolocation.reverse_geocode.enabled', true);
    $property = TrackedProperty::query()->create(['name' => 'Geography explorer', 'slug' => 'geography-explorer', 'currency' => 'MYR']);
    $manage = app(ManageSignalConsent::class);
    $now = CarbonImmutable::now();
    $date = $now->toDateString();

    for ($i = 0; $i < 6; $i++) {
        $manage->grant($property->id, 'geo-' . $i, ['analytics', 'precise_location'], $now->addDay());
        $consent = SignalConsent::query()->where('subject_hash', $manage->subjectHash($property->id, 'geo-' . $i))->firstOrFail();
        $session = SignalSession::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'session_identifier' => 'geo-' . $i, 'started_at' => $now,
            'country_code' => 'SG', 'country_source' => 'cloudflare',
            'resolved_country_code' => 'MY', 'resolved_state' => 'Selangor',
            'resolved_city' => $i < 5 ? 'Shah Alam' : 'Subang Jaya',
            'geolocation_captured_at' => $now->addSecond(), 'device_type' => 'mobile',
        ]);
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id, 'consent_id' => $consent->id,
            'signal_session_id' => $session->id, 'event_name' => 'page_view',
            'event_category' => 'page_view', 'occurred_at' => $now,
        ]);
    }

    $read = app(AnalyticsRead::class);
    $approximate = new AnalyticsQuery($date, $date, propertyId: $property->id, metric: 'sessions', dimensions: ['approximate_country', 'country_source']);
    $resolved = new AnalyticsQuery($date, $date, propertyId: $property->id, metric: 'sessions', dimensions: ['region', 'city']);

    expect($read->query($approximate)['rows'])->toBe([['dimensions' => ['approximate_country' => 'SG', 'country_source' => 'cloudflare'], 'value' => '6']])
        ->and($read->query($resolved)['rows'])->toBe([['dimensions' => ['region' => 'Selangor', 'city' => 'Shah Alam'], 'value' => '5']]);

    $manage->withdraw($property->id, 'geo-0');

    expect($read->query($resolved)['rows'])->toBe([])
        ->and(fn () => new AnalyticsQuery($date, $date, metric: 'distinct', field: 'city'))->toThrow(InvalidArgumentException::class);
});

it('calculates stickiness using distinct actors and the last property-local calendar day', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Stickiness', 'slug' => 'stickiness', 'timezone' => 'Asia/Kuala_Lumpur']);
    $read = app(AnalyticsRead::class);
    $first = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'external_id' => 'first-sticky']);
    $second = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'external_id' => 'second-sticky']);

    foreach ([
        [$first->id, '2026-10-01T01:00:00Z'],
        [$second->id, '2026-10-01T02:00:00Z'],
        [$first->id, '2026-10-06T16:00:00Z'],
        [$first->id, '2026-10-07T02:00:00Z'],
        [$second->id, '2026-10-07T16:00:00Z'],
    ] as [$actor, $time]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id, 'signal_identity_id' => $actor,
            'event_name' => 'custom.active', 'event_category' => 'engagement', 'occurred_at' => $time,
        ]);
    }

    $week = new AnalyticsQuery('2026-10-01', '2026-10-07', propertyId: $property->id, metric: 'dau_wau');
    $month = new AnalyticsQuery('2026-09-08', '2026-10-07', propertyId: $property->id, metric: 'dau_mau');
    $frequency = new AnalyticsQuery('2026-10-01', '2026-10-07', propertyId: $property->id, metric: 'frequency');

    foreach ([$week, $month] as $query) {
        $report = SavedSignalReport::query()->create([
            'tracked_property_id' => $property->id, 'name' => $query->metric, 'slug' => $query->metric,
            'report_type' => 'event_explorer', 'settings' => ['metric' => $query->metric],
        ]);
        $saved = AnalyticsQuery::fromSettings($query->from, $query->until, $property->id, null, $report->normalizedSettings());

        expect($saved->settings())->toBe($query->settings())
            ->and((float) $read->query($saved)['rows'][0]['value'])->toBe(50.0);
    }

    expect((float) $read->query($week)['rows'][0]['value'])->toBe(50.0)
        ->and((float) $read->query($month)['rows'][0]['value'])->toBe(50.0)
        ->and((float) $read->query($frequency)['rows'][0]['value'])->toBe(2.0)
        ->and(fn () => new AnalyticsQuery('2026-10-01', '2026-10-06', propertyId: $property->id, metric: 'dau_wau'))->toThrow(InvalidArgumentException::class);
});

it('rejects malformed property identifiers and fails closed on malformed segment identifiers', function (): void {
    $read = app(AnalyticsRead::class);
    $property = TrackedProperty::query()->create(['name' => 'Malformed scope', 'slug' => 'malformed-scope']);
    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id, 'event_name' => 'custom.scoped',
        'event_category' => 'engagement', 'occurred_at' => '2026-10-01T10:00:00Z',
    ]);

    expect(fn () => $read->query(new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: 'malformed')))
        ->toThrow(InvalidArgumentException::class)
        ->and($read->query(new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id, segmentId: 'malformed', dimensions: ['event_name']))['rows'])->toBe([]);
});

it('reopens a saved navigation metric query without mixing metrics, releases or units', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'RUM', 'slug' => 'rum', 'timezone' => 'UTC']);
    $other = TrackedProperty::query()->create(['name' => 'Other RUM', 'slug' => 'other-rum']);

    foreach ([[$property->id, 'LCP', 'ms', 100, 'v1'], [$property->id, 'LCP', 'ms', 300, 'v1'], [$property->id, 'LCP', 'ms', 500, 'v2'], [$property->id, 'CLS', 'cls_milli', 999, 'v1'], [$property->id, 'FCP', 'ms', 999, 'v1'], [$other->id, 'LCP', 'ms', 999, 'v1']] as [$id, $name, $unit, $value, $release]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $id, 'event_name' => 'custom.performance.metric',
            'event_category' => 'performance', 'occurred_at' => '2026-10-01T10:00:00Z', 'path' => '/catalog',
            'properties' => ['metric_name' => $name, 'metric_unit' => $unit, 'metric_value' => $value, 'release_version' => $release],
        ]);
    }

    $query = new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id, eventNames: ['custom.performance.metric'], metric: 'percentile', field: 'properties.metric_value', dimensions: ['path', 'release_version'], conditions: [
        ['field' => 'properties.metric_name', 'operator' => 'equals', 'value' => 'LCP'],
        ['field' => 'properties.metric_unit', 'operator' => 'equals', 'value' => 'ms'],
    ], percentile: 50);
    $report = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id, 'name' => 'LCP by release', 'slug' => 'lcp-by-release',
        'report_type' => 'event_explorer', 'settings' => $query->settings(),
    ]);
    $saved = AnalyticsQuery::fromSettings($query->from, $query->until, $property->id, null, $report->normalizedSettings());
    $read = app(AnalyticsRead::class);
    $result = $read->query($saved);
    $values = [];

    foreach ($result['rows'] as $row) {
        expect($row['dimensions']['path'])->toBe('/catalog');
        $values[$row['dimensions']['release_version']] = (float) $row['value'];
    }

    expect($saved->settings())->toBe($query->settings())
        ->and($result)->toBe($read->query($query))
        ->and($values)->toHaveCount(2)
        ->and($values['v1'])->toBe(200.0)
        ->and($values['v2'])->toBe(500.0)
        ->and($read->query($saved->previousPeriod())['rows'])->toBe([]);
});

it('keeps clicks out of ordinary report membership while treating scroll depth as analytics', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Private report membership', 'slug' => 'private-report-membership']);
    $now = CarbonImmutable::now();
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'anonymous_id' => 'private-map-visitor', 'first_seen_at' => $now, 'last_seen_at' => $now]);
    $session = SignalSession::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'signal_identity_id' => $identity->id, 'session_identifier' => 'private-map-session', 'started_at' => $now]);

    foreach (['custom.engagement.heatmap_click', 'custom.engagement.scroll', 'page_view'] as $name) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id, 'signal_identity_id' => $identity->id,
            'signal_session_id' => $session->id, 'event_name' => $name, 'event_category' => 'engagement',
            'occurred_at' => $now->subMinute(), 'path' => '/private-map',
        ]);
    }

    $segment = SignalSegment::query()->create([
        'name' => 'Private observation', 'slug' => 'private-observation',
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'custom.engagement.heatmap_click']],
    ]);

    $filter = app(SignalSegmentReportFilter::class);
    $metric = app(EventMetricQuery::class);

    expect($filter->applyToEventQuery(SignalEvent::query(), null)->pluck('event_name')->sort()->values()->all())->toBe(['custom.engagement.scroll', 'page_view'])
        ->and($filter->applyToEventQuery(SignalEvent::query(), $segment->id)->count())->toBe(0)
        ->and($filter->applyToSessionQuery(SignalSession::query(), $segment->id)->count())->toBe(0)
        ->and($filter->applyToIdentityQuery(SignalIdentity::query(), $segment->id)->count())->toBe(0)
        ->and($metric->value(new EventMetric('event_count', $property->id, 10, ['event_names' => ['custom.engagement.heatmap_click']], null, $now)))->toBe(0.0)
        ->and($metric->value(new EventMetric('event_count', $property->id, 10, ['event_names' => ['custom.engagement.scroll']], null, $now)))->toBe(1.0)
        ->and($metric->value(new EventMetric('event_count', $property->id, 10, [], null, $now)))->toBe(2.0);
});
