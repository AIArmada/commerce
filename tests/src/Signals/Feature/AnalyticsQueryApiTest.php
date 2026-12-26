<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\AnalyticsExport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;

uses(SignalsTestCase::class);

it('requires opt-in authentication and authorization and isolates owner-scoped queries', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'API', 'slug' => 'api', 'currency' => 'MYR']);
    SignalEvent::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'event_name' => 'custom.api', 'event_category' => 'engagement', 'occurred_at' => '2026-10-01T12:00:00Z']);
    $payload = ['from' => '2026-10-01', 'until' => '2026-10-02', 'property_id' => $property->id, 'settings' => ['metric' => 'count', 'dimensions' => []]];
    $url = '/api/signals/analytics/query';
    $user = User::query()->firstOrFail();

    $this->postJson($url, $payload)->assertNotFound();
    $this->actingAs($user)->postJson($url, $payload)->assertNotFound();
    config()->set('signals.http.analytics_enabled', true);
    auth()->forgetGuards();
    $this->postJson($url, $payload)->assertUnauthorized();
    $this->actingAs($user);
    Gate::define(SignalPermission::ReportView, static fn (): bool => false);
    $this->postJson($url, $payload)->assertForbidden();
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('rows.0.value', '1');
    $this->postJson($url, [...$payload, 'settings' => ['sql' => 'SELECT 1']])->assertUnprocessable();

    $other = User::query()->create(['name' => 'Other', 'email' => 'other-analytics-api@example.test', 'password' => 'secret']);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($other));
    $this->actingAs($other)->postJson($url, $payload)->assertNotFound();
});

it('discovers the configured event catalog without accessing telemetry', function (): void {
    $this->artisan('signals:catalog')->expectsOutputToContain('unknown_event_policy')->expectsOutputToContain('event_ratio')->assertSuccessful();
});

it('rejects non-list analytics query constructor inputs', function (): void {
    expect(fn (): AnalyticsQuery => new AnalyticsQuery('2026-10-01', '2026-10-02', dimensions: ['dimension' => 'path']))->toThrow(InvalidArgumentException::class);
    expect(fn (): AnalyticsQuery => new AnalyticsQuery('2026-10-01', '2026-10-02', eventNames: ['event' => 'custom.api']))->toThrow(InvalidArgumentException::class);
    expect(fn (): AnalyticsQuery => new AnalyticsQuery('2026-10-01', '2026-10-02', conditions: ['condition' => ['field' => 'path', 'operator' => 'equals', 'value' => '/']]))->toThrow(InvalidArgumentException::class);
});

it('requires explicit global reporting authorization even with owner scoping disabled', function (): void {
    config()->set('signals.owner.enabled', false);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));
    $query = new AnalyticsQuery('2026-10-01', '2026-10-02');
    $analytics = app(AnalyticsRead::class);

    expect(fn () => $analytics->query($query))->toThrow(NoCurrentOwnerException::class);
    $result = OwnerContext::withOwner(null, fn (): array => $analytics->query($query));
    expect($result['rows'][0]['value'])->toBe('0');
});

it('supports declared scalar and array custom dimensions while keeping privacy and validation', function (): void {
    expect(fn (): AnalyticsQuery => new AnalyticsQuery('2026-10-01', '2026-10-02', dimensions: ['surface']))
        ->toThrow(InvalidArgumentException::class);

    config()->set('signals.reporting.custom_dimensions', ['path']);
    expect(fn (): array => AnalyticsQuery::customDimensions())->toThrow(InvalidArgumentException::class);

    config()->set('signals.reporting.custom_dimensions', ['value']);
    expect(fn (): array => AnalyticsQuery::customDimensions())->toThrow(InvalidArgumentException::class);

    config()->set('signals.reporting.custom_dimensions', ['Bad-Key']);
    expect(fn (): array => AnalyticsQuery::customDimensions())->toThrow(InvalidArgumentException::class);

    config()->set('signals.reporting.custom_dimensions', ['surface', 'filter_keys']);
    config()->set('signals.reporting.privacy.suppression_scope', 'sensitive');

    $property = TrackedProperty::query()->create(['name' => 'Discovery', 'slug' => 'discovery', 'currency' => 'MYR']);
    SignalEvent::query()->create([
        'consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'search.executed',
        'event_category' => 'engagement',
        'properties' => ['surface' => 'events', 'filter_keys' => ['language_codes', 'district'], 'result_count' => 0],
        'property_types' => ['surface' => 'string', 'filter_keys' => 'array', 'result_count' => 'number'],
        'occurred_at' => '2026-10-01T10:00:00Z',
    ]);
    SignalEvent::query()->create([
        'consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'listing.filtered',
        'event_category' => 'engagement',
        'properties' => ['surface' => 'events', 'filter_keys' => ['district', 'language_codes'], 'result_count' => 0],
        'property_types' => ['surface' => 'string', 'filter_keys' => 'array', 'result_count' => 'number'],
        'occurred_at' => '2026-10-01T11:00:00Z',
    ]);
    SignalEvent::query()->create([
        'consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'search.executed',
        'event_category' => 'engagement',
        'properties' => ['surface' => 'institutions', 'filter_keys' => [], 'result_count' => 0],
        'property_types' => ['surface' => 'string', 'filter_keys' => 'array', 'result_count' => 'number'],
        'occurred_at' => '2026-10-01T12:00:00Z',
    ]);
    SignalEvent::query()->create([
        'consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'search.executed',
        'event_category' => 'engagement',
        'properties' => ['surface' => ['secret' => 'hidden'], 'filter_keys' => ['district', ['nested'], ['secret' => 'hidden'], null, 42, true], 'result_count' => 0],
        'property_types' => ['surface' => 'object', 'filter_keys' => 'array', 'result_count' => 'number'],
        'occurred_at' => '2026-10-01T13:00:00Z',
    ]);

    $analytics = app(AnalyticsRead::class);

    $grouped = $analytics->query(new AnalyticsQuery(
        from: '2026-10-01',
        until: '2026-10-02',
        propertyId: $property->id,
        eventNames: ['search.executed', 'listing.filtered'],
        metric: 'count',
        dimensions: ['surface', 'filter_keys'],
        conditions: [['field' => 'properties.result_count', 'operator' => 'equals', 'value' => '0']],
    ));

    expect($grouped['rows'])->toBe([
        ['dimensions' => ['surface' => 'events', 'filter_keys' => 'district,language_codes'], 'value' => '2'],
        ['dimensions' => ['surface' => 'institutions', 'filter_keys' => null], 'value' => '1'],
        ['dimensions' => ['surface' => null, 'filter_keys' => '42,district,true'], 'value' => '1'],
    ]);

    config()->set('signals.http.analytics_enabled', true);
    $user = User::query()->firstOrFail();
    $this->actingAs($user);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);

    $this->postJson('/api/signals/analytics/query', [
        'from' => '2026-10-01',
        'until' => '2026-10-02',
        'property_id' => $property->id,
        'settings' => [
            'event_names' => ['search.executed', 'listing.filtered'],
            'metric' => 'count',
            'dimensions' => ['surface', 'filter_keys'],
            'conditions' => [['field' => 'properties.result_count', 'operator' => 'equals', 'value' => '0']],
        ],
    ])->assertOk()->assertJsonPath('rows.2.dimensions.filter_keys', '42,district,true');

    $exported = $analytics->queryForExport(new AnalyticsQuery(
        from: '2026-10-01',
        until: '2026-10-02',
        propertyId: $property->id,
        eventNames: ['search.executed', 'listing.filtered'],
        metric: 'count',
        dimensions: ['surface', 'filter_keys'],
    ));
    $csv = implode('', iterator_to_array(AnalyticsExport::chunks($exported, 'csv')));
    expect($csv)->toContain('"surface","filter_keys","value"')
        ->not->toContain('secret')
        ->not->toContain('nested');

    $distinctUngrouped = $analytics->query(new AnalyticsQuery(
        from: '2026-10-01',
        until: '2026-10-02',
        propertyId: $property->id,
        eventNames: ['search.executed', 'listing.filtered'],
        metric: 'distinct',
        field: 'filter_keys',
        dimensions: [],
    ));
    expect($distinctUngrouped['rows'])->toBe([['dimensions' => [], 'value' => '2']]);

    $distinct = $analytics->query(new AnalyticsQuery(
        from: '2026-10-01',
        until: '2026-10-02',
        propertyId: $property->id,
        eventNames: ['search.executed', 'listing.filtered'],
        metric: 'distinct',
        field: 'filter_keys',
        dimensions: ['surface', 'filter_keys'],
    ));
    expect($distinct['rows'])->toBe([
        ['dimensions' => ['surface' => 'events', 'filter_keys' => 'district,language_codes'], 'value' => '1'],
        ['dimensions' => ['surface' => null, 'filter_keys' => '42,district,true'], 'value' => '1'],
        ['dimensions' => ['surface' => 'institutions', 'filter_keys' => null], 'value' => '0'],
    ]);

    $percentile = $analytics->query(new AnalyticsQuery(
        from: '2026-10-01',
        until: '2026-10-02',
        propertyId: $property->id,
        eventNames: ['search.executed', 'listing.filtered'],
        metric: 'percentile',
        field: 'properties.result_count',
        dimensions: ['surface', 'filter_keys'],
        percentile: 95.0,
    ));
    expect($percentile['rows'])->toHaveCount(3)
        ->and($percentile['rows'][0]['value'])->toBe('0');

    config()->set('signals.reporting.privacy.suppression_scope', 'exports');
    config()->set('signals.reporting.privacy.min_cohort_size', 5);
    expect($analytics->query(new AnalyticsQuery('2026-10-01', '2026-10-02', propertyId: $property->id, dimensions: ['surface']))['rows'])->toHaveCount(3)
        ->and($analytics->queryForExport(new AnalyticsQuery('2026-10-01', '2026-10-02', propertyId: $property->id, dimensions: ['surface']))['rows'])->toBe([]);

    config()->set('signals.reporting.privacy.suppression_scope', 'all_breakdowns');
    $suppressed = $analytics->query(new AnalyticsQuery(
        from: '2026-10-01',
        until: '2026-10-02',
        propertyId: $property->id,
        dimensions: ['surface'],
    ));

    expect($suppressed['rows'])->toBe([]);

    $stale = new AnalyticsQuery('2026-10-01', '2026-10-02', propertyId: $property->id, dimensions: ['surface']);
    config()->set('signals.reporting.custom_dimensions', []);

    expect(fn () => $analytics->query($stale))->toThrow(InvalidArgumentException::class);

    config()->set('signals.reporting.custom_dimensions', ['surface', 'filter_keys']);
    expect(Artisan::call('signals:catalog'))->toBe(0);
    expect(Artisan::output())->toContain('"surface"', '"filter_keys"');
});
