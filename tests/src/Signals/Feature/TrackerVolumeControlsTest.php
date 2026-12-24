<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Browser\Support\TrackerBundleCache;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Support\EngagementTiming;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function trackerVolumeProperty(string $slug): TrackedProperty
{
    $owner = User::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Tracker Volume ' . $slug,
        'slug' => $slug,
        'write_key' => 'wk-' . $slug,
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
    $property->assignOwner($owner)->save();
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);

    return $property;
}

it('keeps tracker-manifest.php in sync with TrackerBundleCache hashes', function (): void {
    $dir = dirname(__DIR__, 4) . '/packages/signals/resources/js';
    $manifest = require $dir . '/tracker-manifest.php';
    $computed = TrackerBundleCache::computeManifest($dir);

    expect($manifest)->toBe($computed);
});

it('emits tracker volume controls and transport/sampling data attributes with clamping', function (): void {
    config()->set('signals.integrations.browser.auto_inject', false);
    config()->set('signals.integrations.browser.engagement.heartbeat_interval_ms', 120000);
    config()->set('signals.integrations.browser.engagement.max_active_duration_ms', 60000);
    config()->set('signals.integrations.browser.engagement.scroll', false);
    config()->set('signals.integrations.browser.engagement.scroll_thresholds', [100, 50, 50, 150, 0]);
    config()->set('signals.integrations.browser.engagement.impressions', false);
    config()->set('signals.integrations.browser.engagement.max_tracked_elements', 42);
    config()->set('signals.integrations.browser.engagement.forms', false);
    config()->set('signals.integrations.browser.engagement.media', false);
    config()->set('signals.integrations.browser.engagement.outbound_and_downloads', false);
    config()->set('signals.integrations.browser.engagement.friction', false);
    config()->set('signals.integrations.browser.transport.flush_interval_ms', 50000);
    config()->set('signals.integrations.browser.transport.max_batch_size', 90);
    config()->set('signals.ingestion.batch.max_events', 50);
    config()->set('signals.integrations.browser.sampling.rates', [
        'custom.engagement.scroll' => 0.1,
        'custom.performance.metric' => 1.5,
        'custom.engagement.media_progress' => -0.2,
    ]);

    trackerVolumeProperty('volume-controls');
    $path = '/signals-volume-' . Str::lower(Str::random(8));

    $this->app['router']->middleware('web')->get($path, static function () {
        return response(Blade::render('<!doctype html><html><body>@signalsTracker</body></html>'));
    });

    $this->get($path)
        ->assertOk()
        ->assertSee('data-engagement-heartbeat-interval-ms="120000"', false)
        ->assertSee('data-engagement-max-active-duration-ms="120000"', false)
        ->assertSee('data-engagement-scroll="false"', false)
        ->assertSee('data-engagement-scroll-thresholds="[50,100]"', false)
        ->assertSee('data-engagement-impressions="false"', false)
        ->assertSee('data-engagement-max-tracked-elements="42"', false)
        ->assertSee('data-engagement-forms="false"', false)
        ->assertSee('data-engagement-media="false"', false)
        ->assertSee('data-engagement-outbound-and-downloads="false"', false)
        ->assertSee('data-engagement-friction="false"', false)
        ->assertSee('data-transport-flush-interval-ms="30000"', false)
        ->assertSee('data-transport-max-batch-size="50"', false)
        ->assertDontSee('data-sampling-strategy', false)
        ->assertSee('data-sampling-rates="{&quot;custom.engagement.scroll&quot;:0.1,&quot;custom.performance.metric&quot;:1,&quot;custom.engagement.media_progress&quot;:0}"', false);
});

it('aligns PrepareSignalEvent active duration ceiling with browser engagement config and rejects invalid durations', function (): void {
    $property = trackerVolumeProperty('duration-parity');
    $prepare = app(PrepareSignalEvent::class);

    config()->set('signals.integrations.browser.engagement.heartbeat_interval_ms', 15000);
    config()->set('signals.integrations.browser.engagement.max_active_duration_ms', 60000);

    expect(EngagementTiming::maxActiveDurationMs())->toBe(60000);

    expect(fn () => $prepare->prepare($property, [
        'event_name' => 'custom.engagement.active',
        'session_identifier' => 'sess-1',
        'idempotency_key' => 'idem-1',
        'active_duration_milliseconds' => 60001,
    ], trusted: false))->toThrow(InvalidArgumentException::class);

    config()->set('signals.integrations.browser.engagement.heartbeat_interval_ms', 120000);
    expect(EngagementTiming::maxActiveDurationMs())->toBe(120000);

    $prepared = $prepare->prepare($property, [
        'event_name' => 'custom.engagement.active',
        'session_identifier' => 'sess-1',
        'idempotency_key' => 'idem-2',
        'active_duration_milliseconds' => 120000,
    ], trusted: false);

    expect($prepared['activeDuration'])->toBe(120000);

    expect(fn () => $prepare->prepare($property, [
        'event_name' => 'custom.engagement.active',
        'session_identifier' => 'sess-1',
        'idempotency_key' => 'idem-3',
        'active_duration_milliseconds' => 120001,
    ], trusted: false))->toThrow(InvalidArgumentException::class);

    config()->set('signals.integrations.browser.engagement.heartbeat_interval_ms', 500000);
    expect(EngagementTiming::heartbeatIntervalMs())->toBe(300000)
        ->and(EngagementTiming::maxActiveDurationMs())->toBe(300000);

    config()->set('signals.integrations.browser.engagement.heartbeat_interval_ms', 0);
    expect(EngagementTiming::heartbeatIntervalMs())->toBe(0);
});

it('accepts configured active duration ceilings at the browser batch boundary', function (): void {
    $property = trackerVolumeProperty('active-ceiling-http');
    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    config()->set('signals.integrations.browser.consent.enabled', false);
    config()->set('signals.integrations.browser.engagement.heartbeat_interval_ms', 120000);
    config()->set('signals.integrations.browser.engagement.max_active_duration_ms', 120000);

    $now = CarbonImmutable::now()->toIso8601String();
    $event = [
        'event_name' => 'custom.engagement.active',
        'event_category' => 'engagement',
        'anonymous_id' => 'sigv_active_ceiling',
        'session_identifier' => 'sigs_active_ceiling',
        'session_started_at' => $now,
        'occurred_at' => $now,
        'idempotency_key' => 'active-ceiling-ok',
        'active_duration_milliseconds' => 120000,
    ];

    $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [$event],
    ])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[...$event, 'idempotency_key' => 'active-ceiling-bad', 'active_duration_milliseconds' => 120001]],
    ])->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'rejected')
        ->assertJsonPath('receipts.0.code', 'invalid_event');
});

it('uses scale-sane tracker defaults when volume config keys are absent', function (): void {
    config()->set('signals.integrations.browser.auto_inject', false);
    config()->set('signals.integrations.browser.engagement.heartbeat_interval_ms', null);
    config()->set('signals.integrations.browser.transport.flush_interval_ms', null);
    config()->set('signals.integrations.browser.transport.max_batch_size', null);

    trackerVolumeProperty('volume-defaults');
    $path = '/signals-volume-defaults-' . Str::lower(Str::random(8));

    $this->app['router']->middleware('web')->get($path, static function () {
        return response(Blade::render('<!doctype html><html><body>@signalsTracker</body></html>'));
    });

    $this->get($path)
        ->assertOk()
        ->assertSee('data-engagement-heartbeat-interval-ms="60000"', false)
        ->assertSee('data-transport-flush-interval-ms="5000"', false)
        ->assertSee('data-transport-max-batch-size="50"', false);

    expect(EngagementTiming::heartbeatIntervalMs())->toBe(60000);
});
