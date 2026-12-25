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
