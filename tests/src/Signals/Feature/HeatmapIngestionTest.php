<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\BrowserPayloadPolicy;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapObservation;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
});

afterEach(function (): void {
    TrustProxies::flushState();
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

function heatmapIngestionProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create(['name' => 'Heatmaps ' . $slug, 'slug' => $slug, 'currency' => 'MYR']);
}

function heatmapIngestionConfigurePage(TrackedProperty $property, string $path = '/', string $version = 'home-v1'): void
{
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => $path,
        'page_version' => $version,
    ]]);
}

function heatmapIngestionGrant(TrackedProperty $property, string $subject, array $purposes = ['analytics', 'experience_recording']): string
{
    return app(ManageSignalConsent::class)->grant($property->id, $subject, $purposes, CarbonImmutable::now()->addDay());
}

function heatmapIngestionPoint(array $overrides = []): array
{
    return array_replace([
        'page_version' => 'home-v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1200,
        'viewport_height' => 800,
        'document_width' => 1200,
        'document_height' => 1800,
        'scroll_x' => 0,
        'scroll_y' => 900,
        'x_bp' => 5000,
        'y_bp' => 5000,
        'view_id' => (string) Str::uuid(),
        'rage' => false,
        'dead' => false,
    ], $overrides);
}

function heatmapIngestionEvent(array $overrides = []): array
{
    return array_replace([
        'event_name' => 'custom.engagement.heatmap.point',
        'event_category' => 'engagement',
        'path' => '/',
        'properties' => heatmapIngestionPoint(),
    ], $overrides);
}

it('stores spatial events without identities, sessions, projection work or alerts through direct and deferred paths', function (): void {
    $property = heatmapIngestionProperty('heatmap-ingestion-isolation');
    heatmapIngestionConfigurePage($property);
    $directToken = heatmapIngestionGrant($property, 'direct-subject');
    $deferredToken = heatmapIngestionGrant($property, 'deferred-subject');
    $pageToken = heatmapIngestionGrant($property, 'page-subject');

    $direct = app(IngestSignalEvent::class)->handle($property, [...heatmapIngestionEvent(), 'consent_token' => $directToken], false);

    expect($direct->event_name)->toBe('custom.engagement.heatmap.point')
        ->and($direct->event_category)->toBe('engagement')
        ->and($direct->signal_identity_id)->toBeNull()
        ->and($direct->signal_session_id)->toBeNull()
        ->and($direct->active_duration_milliseconds)->toBe(0)
        ->and($direct->consent_id)->not->toBeNull()
        ->and($direct->properties)->toMatchArray(['page_version' => 'home-v1', 'viewport_bucket' => 'desktop'])
        ->and(SignalIdentity::query()->count())->toBe(0)
        ->and(SignalSession::query()->count())->toBe(0)
        ->and(SignalProjectionWork::query()->count())->toBe(0);

    $receipts = app(AcceptSignalInbox::class)->acceptBatch($property, [
        0 => [...heatmapIngestionEvent(), 'consent_token' => $deferredToken, 'idempotency_key' => 'heatmap-deferred-point'],
        1 => [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/',
            'anonymous_id' => 'page-anonymous',
            'session_identifier' => 'page-session',
            'consent_token' => $pageToken,
            'idempotency_key' => 'heatmap-deferred-page',
        ],
    ], false);

    expect($receipts[0]['status'])->toBe('pending')
        ->and($receipts[1]['status'])->toBe('pending')
        ->and(SignalInbox::query()->count())->toBe(2);

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2);

    $deferred = SignalEvent::query()->where('idempotency_key', 'heatmap-deferred-point')->sole();
    $page = SignalEvent::query()->where('idempotency_key', 'heatmap-deferred-page')->sole();

    expect($deferred->signal_identity_id)->toBeNull()
        ->and($deferred->signal_session_id)->toBeNull()
        ->and($deferred->active_duration_milliseconds)->toBe(0)
        ->and($deferred->properties)->toMatchArray(['page_version' => 'home-v1'])
        ->and($page->signal_session_id)->not->toBeNull()
        ->and(SignalIdentity::query()->count())->toBe(1)
        ->and(SignalSession::query()->count())->toBe(1)
        ->and(SignalProjectionWork::query()->whereKey($deferred->id)->exists())->toBeFalse()
        ->and(SignalProjectionWork::query()->whereKey($page->id)->exists())->toBeTrue();
});

it('rejects legacy heatmap events and reserved variants over HTTP and in the event catalog', function (): void {
    $property = heatmapIngestionProperty('heatmap-ingestion-http');
    heatmapIngestionConfigurePage($property);
    $token = heatmapIngestionGrant($property, 'http-subject');

    $valid = [...heatmapIngestionEvent(), 'consent_token' => $token, 'idempotency_key' => 'http-point'];
    $response = $this->withHeaders(['Origin' => 'https://storefront.example'])->postJson('https://storefront.example/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [
            $valid,
            ['event_name' => 'custom.engagement.heatmap_click', 'event_category' => 'engagement', 'idempotency_key' => 'legacy-click', 'consent_token' => $token, 'properties' => ['heatmap_cell' => 1]],
            ['event_name' => 'custom.engagement.heatmap.future', 'event_category' => 'engagement', 'idempotency_key' => 'reserved', 'consent_token' => $token, 'properties' => heatmapIngestionPoint()],
            [...$valid, 'idempotency_key' => 'extra-prop', 'properties' => heatmapIngestionPoint(['shop_secret' => 'private'])],
        ],
    ])->assertAccepted();

    expect($response->json('receipts.0.status'))->toBe('pending')
        ->and($response->json('receipts.1.status'))->toBe('rejected')
        ->and($response->json('receipts.1.code'))->toBe('invalid_event')
        ->and($response->json('receipts.2.status'))->toBe('rejected')
        ->and($response->json('receipts.3.status'))->toBe('rejected');

    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'exempt',
        'marketing' => 'required',
        'identity_linkage' => 'required',
        'precise_location' => 'required',
        'experience_recording' => 'exempt',
    ]);

    $gpc = $this->withHeaders(['Sec-GPC' => '1', 'Origin' => 'https://storefront.example'])->postJson('https://storefront.example/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[...heatmapIngestionEvent(), 'idempotency_key' => 'privacy-gpc']],
    ])->assertAccepted();

    expect($gpc->json('receipts.0.status'))->toBe('rejected')
        ->and($gpc->json('receipts.0.code'))->toBe('consent_denied');

    $this->flushHeaders();

    $dnt = $this->withHeaders(['DNT' => '1', 'Origin' => 'https://storefront.example'])->postJson('https://storefront.example/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[...heatmapIngestionEvent(), 'idempotency_key' => 'privacy-dnt']],
    ])->assertAccepted();

    expect($dnt->json('receipts.0.status'))->toBe('pending');

    $this->flushHeaders();

    $this->withHeaders(['Sec-GPC' => '1', 'Origin' => 'https://storefront.example'])->postJson('https://storefront.example/api/signals/collect/browser-event', [
        'write_key' => $property->write_key,
        ...heatmapIngestionEvent(),
    ])->assertForbidden();

    $this->flushHeaders();
    $this->app->instance('request', Request::create('/', 'GET'));

    $catalog = app(EventCatalog::class);
    expect($catalog->definitions())->toHaveKeys(['custom.engagement.heatmap.point', 'custom.engagement.heatmap.reach'])
        ->and(fn () => $catalog->assertPayload('custom.engagement.heatmap_click', 'browser', []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(BrowserPayloadPolicy::class)->assertEvent('custom.engagement.heatmap_click', []))->toThrow(ValidationException::class)
        ->and(fn () => $catalog->assertPayload('custom.page_event', 'browser', ['page_version' => 'v1']))->toThrow(InvalidArgumentException::class);

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2)
        ->and($property->events()->where('event_name', 'custom.engagement.heatmap.point')->count())->toBe(2);
});

it('processes consent-free spatial batches with exempt experience recording and reuses anonymous actor references', function (): void {
    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'anonymous',
        'marketing' => 'required',
        'identity_linkage' => 'required',
        'precise_location' => 'required',
        'experience_recording' => 'exempt',
    ]);
    $property = heatmapIngestionProperty('heatmap-ingestion-exempt');
    heatmapIngestionConfigurePage($property);

    $receipts = app(AcceptSignalInbox::class)->acceptBatch($property, [
        0 => [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/',
            'anonymous_id' => 'exempt-anon',
            'session_identifier' => 'exempt-session',
            'idempotency_key' => 'exempt-page',
        ],
        1 => [
            ...heatmapIngestionEvent(),
            'anonymous_id' => 'exempt-anon',
            'session_identifier' => 'exempt-session',
            'idempotency_key' => 'exempt-heatmap',
        ],
    ], false);

    expect($receipts[0]['status'])->toBe('pending')
        ->and($receipts[1]['status'])->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2);

    $page = SignalEvent::query()->where('idempotency_key', 'exempt-page')->sole();
    $heatmap = SignalEvent::query()->where('idempotency_key', 'exempt-heatmap')->sole();

    expect($page->consent_id)->toBeNull()
        ->and($page->consent_basis)->toBe('anonymous')
        ->and($heatmap->consent_id)->toBeNull()
        ->and($heatmap->consent_basis)->toBe('exempt')
        ->and($heatmap->signal_identity_id)->not->toBeNull()
        ->and($heatmap->signal_identity_id)->toBe($page->signal_identity_id)
        ->and($heatmap->signal_session_id)->not->toBeNull()
        ->and($heatmap->signal_session_id)->toBe($page->signal_session_id)
        ->and(SignalIdentity::query()->count())->toBe(1)
        ->and(SignalSession::query()->count())->toBe(1)
        ->and(SignalProjectionWork::query()->whereKey($heatmap->id)->exists())->toBeFalse()
        ->and(SignalProjectionWork::query()->whereKey($page->id)->exists())->toBeTrue();
});

it('validates scroll milestones and reach geometry strictly', function (): void {
    $property = heatmapIngestionProperty('heatmap-ingestion-geometry');
    heatmapIngestionConfigurePage($property);
    $token = heatmapIngestionGrant($property, 'geometry-subject');
    $ingest = app(IngestSignalEvent::class);

    $scroll = $ingest->handle($property, [
        'event_name' => 'custom.engagement.scroll',
        'event_category' => 'engagement',
        'path' => '/',
        'consent_token' => $token,
        'properties' => ['depth_percent' => 50, 'viewport_class' => 'desktop'],
    ], false);

    expect($scroll->properties)->toBe(['depth_percent' => 50]);

    foreach ([
        ['event_name' => 'custom.engagement.scroll', 'properties' => ['depth_percent' => 32]],
        ['event_name' => 'custom.engagement.scroll', 'properties' => ['depth_percent' => 50, 'page_version' => 'home-v1']],
        ['event_name' => 'custom.engagement.heatmap_scroll', 'properties' => ['depth_percent' => 50]],
        ['event_name' => 'custom.engagement.heatmap.point', 'properties' => heatmapIngestionPoint(['x_bp' => 10001])],
        ['event_name' => 'custom.engagement.heatmap.point', 'properties' => heatmapIngestionPoint(['element_key' => 'hero'])],
        ['event_name' => 'custom.engagement.heatmap.reach', 'properties' => [...heatmapIngestionPoint(), 'reach_bp' => 9999]],
    ] as $invalid) {
        expect(fn () => $ingest->handle($property, [...$invalid, 'path' => '/', 'event_category' => 'engagement', 'consent_token' => $token], false))
            ->toThrow(InvalidArgumentException::class);
    }

    $reach = $ingest->handle($property, [
        'event_name' => 'custom.engagement.heatmap.reach',
        'event_category' => 'engagement',
        'path' => '/',
        'consent_token' => $token,
        'properties' => [
            'page_version' => 'home-v1',
            'viewport_bucket' => 'desktop',
            'viewport_width' => 1200,
            'viewport_height' => 800,
            'document_width' => 1200,
            'document_height' => 3000,
            'scroll_x' => 0,
            'scroll_y' => 600,
            'view_id' => (string) Str::uuid(),
            'reach_bp' => 4667,
        ],
    ], false);

    expect(HeatmapObservation::isExperienceEvent($reach->event_name))->toBeTrue()
        ->and($reach->properties)->toMatchArray(['reach_bp' => 4667])
        ->and($reach->signal_session_id)->toBeNull()
        ->and($reach->signal_identity_id)->toBeNull();
});

it('enforces live experience consent for heatmap observations and strips non-spatial fields', function (): void {
    $property = heatmapIngestionProperty('heatmap-ingestion-consent');
    heatmapIngestionConfigurePage($property);
    $analyticsOnly = heatmapIngestionGrant($property, 'analytics-only', ['analytics']);

    expect(fn () => app(IngestSignalEvent::class)->handle($property, [...heatmapIngestionEvent(), 'consent_token' => $analyticsOnly], false))
        ->toThrow(SignalConsentDenied::class);

    $token = heatmapIngestionGrant($property, 'spatial-subject');
    $event = app(IngestSignalEvent::class)->handle($property, [
        ...heatmapIngestionEvent(),
        'consent_token' => $token,
        'external_id' => 'private-account',
        'anonymous_id' => 'private-anonymous',
        'email' => 'private@example.test',
        'traits' => ['email' => 'private@example.test'],
        'session_identifier' => 'private-session',
        'session_started_at' => CarbonImmutable::now()->toIso8601String(),
        'active_duration_milliseconds' => 15000,
        'url' => 'https://storefront.example/?token=secret',
        'referrer' => 'https://elsewhere.example/private',
        'utm_source' => 'private-campaign',
        'occurred_at' => CarbonImmutable::now()->toIso8601String(),
    ], false);

    expect($event->url)->toBeNull()
        ->and($event->referrer)->toBeNull()
        ->and($event->source)->toBeNull()
        ->and($event->active_duration_milliseconds)->toBe(0)
        ->and($event->signal_identity_id)->toBeNull()
        ->and($event->signal_session_id)->toBeNull()
        ->and($event->properties)->not->toHaveKey('email')
        ->and($event->properties)->not->toHaveKey('external_id')
        ->and(SignalIdentity::query()->count())->toBe(0)
        ->and(SignalSession::query()->count())->toBe(0);

    expect(DB::table((new SignalEvent)->getTable())->where('id', $event->id)->value('url'))->toBeNull();
});

it('enforces the approved origin for single and batch spatial browser events', function (): void {
    $property = heatmapIngestionProperty('heatmap-ingestion-origin');
    heatmapIngestionConfigurePage($property);
    $token = heatmapIngestionGrant($property, 'origin-subject');
    $event = [...heatmapIngestionEvent(), 'consent_token' => $token];

    $acceptedBatch = $this->withHeaders(['Origin' => 'https://storefront.example'])
        ->postJson('https://storefront.example/api/signals/collect/browser-batch', [
            'write_key' => $property->write_key,
            'events' => [[...$event, 'idempotency_key' => 'origin-batch-ok']],
        ])->assertAccepted();

    expect($acceptedBatch->json('receipts.0.status'))->toBe('pending');

    $this->flushHeaders();
    $acceptedSingle = $this->withHeaders(['Origin' => 'https://storefront.example'])
        ->postJson('https://storefront.example/api/signals/collect/browser-event', [
            'write_key' => $property->write_key, ...$event, 'idempotency_key' => 'origin-single-ok',
        ])->assertAccepted();

    expect($acceptedSingle->json('data.event_id'))->not->toBeEmpty();

    $this->flushHeaders();
    $mismatchedOriginBatch = $this->withHeaders(['Origin' => 'https://evil.example'])
        ->postJson('https://storefront.example/api/signals/collect/browser-batch', [
            'write_key' => $property->write_key,
            'events' => [[...$event, 'idempotency_key' => 'origin-batch-bad-origin']],
        ])->assertAccepted();

    expect($mismatchedOriginBatch->json('receipts.0.status'))->toBe('rejected')
        ->and($mismatchedOriginBatch->json('receipts.0.code'))->toBe('invalid_event');

    $this->flushHeaders();
    $mismatchedHostBatch = $this->withHeaders(['Origin' => 'https://storefront.example'])
        ->postJson('https://evil.example/api/signals/collect/browser-batch', [
            'write_key' => $property->write_key,
            'events' => [[...$event, 'idempotency_key' => 'origin-batch-bad-host']],
        ])->assertAccepted();

    expect($mismatchedHostBatch->json('receipts.0.status'))->toBe('rejected')
        ->and($mismatchedHostBatch->json('receipts.0.code'))->toBe('invalid_event');

    $this->flushHeaders();
    $missingOriginBatch = $this->postJson('https://storefront.example/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[...$event, 'idempotency_key' => 'origin-batch-missing']],
    ])->assertAccepted();

    expect($missingOriginBatch->json('receipts.0.status'))->toBe('rejected')
        ->and($missingOriginBatch->json('receipts.0.code'))->toBe('invalid_event');

    $this->flushHeaders();
    $forwardedBatch = $this->withHeaders([
        'Origin' => 'https://evil.example',
        'X-Forwarded-Host' => 'storefront.example',
        'X-Forwarded-Proto' => 'https',
    ])->postJson('https://evil.example/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[...$event, 'idempotency_key' => 'origin-batch-forwarded']],
    ])->assertAccepted();

    expect($forwardedBatch->json('receipts.0.status'))->toBe('rejected')
        ->and($forwardedBatch->json('receipts.0.code'))->toBe('invalid_event');

    $this->flushHeaders();
    $this->withHeaders(['Origin' => 'https://evil.example'])
        ->postJson('https://storefront.example/api/signals/collect/browser-event', [
            'write_key' => $property->write_key, ...$event, 'idempotency_key' => 'origin-single-bad-origin',
        ])->assertUnprocessable();

    $this->flushHeaders();
    $this->withHeaders(['Origin' => 'https://storefront.example'])
        ->postJson('https://evil.example/api/signals/collect/browser-event', [
            'write_key' => $property->write_key, ...$event, 'idempotency_key' => 'origin-single-bad-host',
        ])->assertUnprocessable();

    $this->flushHeaders();
    $this->postJson('https://storefront.example/api/signals/collect/browser-event', [
        'write_key' => $property->write_key, ...$event, 'idempotency_key' => 'origin-single-missing',
    ])->assertUnprocessable();

    $this->flushHeaders();
    $pageViewBatch = $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/',
            'anonymous_id' => 'origin-page-anonymous',
            'session_identifier' => 'origin-page-session',
            'consent_token' => $token,
            'idempotency_key' => 'origin-page-view',
        ]],
    ])->assertAccepted();

    expect($pageViewBatch->json('receipts.0.status'))->toBe('pending');
});

it('keeps bounced sessions bounced when consent-exempt spatial observations reference them', function (): void {
    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'anonymous',
        'marketing' => 'required',
        'identity_linkage' => 'exempt',
        'precise_location' => 'disabled',
        'experience_recording' => 'exempt',
    ]);
    $now = CarbonImmutable::now();
    $ingest = app(IngestSignalEvent::class);

    $property = heatmapIngestionProperty('heatmap-bounce-direct');
    heatmapIngestionConfigurePage($property);
    $ingest->handle($property, [
        'event_name' => 'custom.engagement.active',
        'event_category' => 'engagement',
        'path' => '/',
        'anonymous_id' => 'bounce-anon',
        'session_identifier' => 'bounce-session',
        'occurred_at' => $now->toIso8601String(),
    ], false);
    $ingest->handle($property, [
        ...heatmapIngestionEvent(),
        'anonymous_id' => 'bounce-anon',
        'session_identifier' => 'bounce-session',
        'occurred_at' => $now->toIso8601String(),
    ], false);
    $ingest->handle($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/',
        'anonymous_id' => 'bounce-anon',
        'session_identifier' => 'bounce-session',
        'occurred_at' => $now->toIso8601String(),
    ], false);

    expect(SignalSession::query()->where('tracked_property_id', $property->id)->where('session_identifier', 'bounce-session')->sole()->bounced_at)->not->toBeNull();

    $inboxProperty = heatmapIngestionProperty('heatmap-bounce-inbox');
    heatmapIngestionConfigurePage($inboxProperty);
    app(AcceptSignalInbox::class)->acceptBatch($inboxProperty, [
        0 => [
            'event_name' => 'custom.engagement.active',
            'event_category' => 'engagement',
            'path' => '/',
            'anonymous_id' => 'bounce-inbox-anon',
            'session_identifier' => 'bounce-inbox-session',
            'idempotency_key' => 'aa-bounce-active',
        ],
        1 => [
            ...heatmapIngestionEvent(),
            'anonymous_id' => 'bounce-inbox-anon',
            'session_identifier' => 'bounce-inbox-session',
            'idempotency_key' => 'zz-bounce-heatmap',
        ],
    ], false);
    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2);

    app(AcceptSignalInbox::class)->acceptBatch($inboxProperty, [
        0 => [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/',
            'anonymous_id' => 'bounce-inbox-anon',
            'session_identifier' => 'bounce-inbox-session',
            'idempotency_key' => 'bounce-page',
        ],
    ], false);
    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1);

    expect(SignalSession::query()->where('tracked_property_id', $inboxProperty->id)->where('session_identifier', 'bounce-inbox-session')->sole()->bounced_at)->not->toBeNull();
});

it('logs the rejection reason for rejected heatmap batch events', function (): void {
    Log::spy();
    $property = heatmapIngestionProperty('heatmap-ingestion-reason');
    heatmapIngestionConfigurePage($property);
    $token = heatmapIngestionGrant($property, 'reason-subject');
    $event = [...heatmapIngestionEvent(), 'consent_token' => $token, 'idempotency_key' => 'reason-bad-origin'];

    $response = $this->withHeaders(['Origin' => 'https://evil.example'])
        ->postJson('https://storefront.example/api/signals/collect/browser-batch', [
            'write_key' => $property->write_key,
            'events' => [$event],
        ])->assertAccepted();

    expect($response->json('receipts.0'))->toBe([
        'index' => 0,
        'status' => 'rejected',
        'code' => 'invalid_event',
    ]);

    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
        return $message === 'signals.ingestion.batch'
            && ($context['rejected'] ?? 0) === 1
            && ($context['rejection_reasons'] ?? []) === ['Heatmap observation origin does not match the approved origin.'];
    })->once();
});

it('logs stage-2 acceptance rejection reasons for heatmap geometry and consent failures without exposing receipt details', function (): void {
    Log::spy();
    $property = heatmapIngestionProperty('heatmap-ingestion-stage2-reasons');
    heatmapIngestionConfigurePage($property);
    $token = heatmapIngestionGrant($property, 'stage2-subject');

    $badGeometry = [
        ...heatmapIngestionEvent(['properties' => heatmapIngestionPoint(['scroll_y' => 0, 'y_bp' => 5000])]),
        'consent_token' => $token,
        'idempotency_key' => 'stage2-bad-geometry',
    ];
    $missingConsent = [
        ...heatmapIngestionEvent(),
        'idempotency_key' => 'stage2-missing-consent',
    ];

    $response = $this->withHeaders(['Origin' => 'https://storefront.example'])
        ->postJson('https://storefront.example/api/signals/collect/browser-batch', [
            'write_key' => $property->write_key,
            'events' => [$badGeometry, $missingConsent],
        ])->assertAccepted();

    expect($response->json('receipts.0'))->toBe([
        'index' => 0,
        'status' => 'rejected',
        'code' => 'invalid_event',
    ])->and($response->json('receipts.1'))->toBe([
        'index' => 1,
        'status' => 'rejected',
        'code' => 'consent_denied',
    ]);

    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
        return $message === 'signals.ingestion.batch'
            && ($context['rejected'] ?? 0) === 2
            && ($context['rejection_reasons'] ?? []) === [
                'Heatmap point position is outside the visible document geometry.',
                'Signals collection requires an active consent grant for this property and purpose.',
            ];
    })->once();
});

it('sanitizes schema validation failures and caps deduplicated batch rejection reasons at five', function (): void {
    Log::spy();
    $property = heatmapIngestionProperty('heatmap-ingestion-cap');
    heatmapIngestionConfigurePage($property);
    $token = heatmapIngestionGrant($property, 'cap-subject');

    $response = $this->withHeaders(['Origin' => 'https://storefront.example'])
        ->postJson('https://storefront.example/api/signals/collect/browser-batch', [
            'write_key' => $property->write_key,
            'events' => [
                'not-an-array',
                'also-not-an-array',
                [...heatmapIngestionEvent(), 'consent_token' => 'super-secret-short-token', 'idempotency_key' => 'cap-bad-token'],
                [...heatmapIngestionEvent(['event_name' => 'custom.engagement.heatmap.unknown']), 'consent_token' => $token, 'idempotency_key' => 'cap-reserved-variant'],
                [...heatmapIngestionEvent(), 'revenue_minor' => 100, 'consent_token' => $token, 'idempotency_key' => 'cap-forbidden-field'],
                [...heatmapIngestionEvent(['properties' => heatmapIngestionPoint(['page_version' => 'unapproved-v9'])]), 'consent_token' => $token, 'idempotency_key' => 'cap-unapproved-page'],
                [...heatmapIngestionEvent(['properties' => heatmapIngestionPoint(['x_bp' => 10001])]), 'consent_token' => $token, 'idempotency_key' => 'cap-geometry-overflow'],
            ],
        ])->assertAccepted();

    expect($response->json('receipts'))->toHaveCount(7);

    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
        $reasons = $context['rejection_reasons'] ?? [];

        return $message === 'signals.ingestion.batch'
            && ($context['rejected'] ?? 0) === 7
            && $reasons === [
                'Invalid event envelope.',
                'Invalid consent_token (size).',
                'Reserved Signals heatmap event variant is not allowed.',
                'Financial and transaction identifiers require the signed server-outcome route.',
                'Heatmap page is not approved.',
            ]
            && ! str_contains(json_encode($reasons, JSON_THROW_ON_ERROR), 'super-secret-short-token');
    })->once();
});

it('accepts tls-terminated reverse proxy heatmap batches only when proxies are trusted and raw host is preserved', function (): void {
    Log::spy();
    $property = heatmapIngestionProperty('heatmap-ingestion-proxy');
    heatmapIngestionConfigurePage($property);
    $token = heatmapIngestionGrant($property, 'proxy-subject');

    TrustProxies::at([]);
    $untrusted = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders([
            'Origin' => 'https://storefront.example',
            'X-Forwarded-Proto' => 'https',
        ])
        ->postJson('http://storefront.example/api/signals/collect/browser-batch', [
            'write_key' => $property->write_key,
            'events' => [[...heatmapIngestionEvent(), 'consent_token' => $token, 'idempotency_key' => 'proxy-untrusted']],
        ])->assertAccepted();

    expect($untrusted->json('receipts.0.status'))->toBe('rejected')
        ->and($untrusted->json('receipts.0.code'))->toBe('invalid_event');

    $this->flushHeaders();
    TrustProxies::at(['127.0.0.1']);
    $trusted = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders([
            'Origin' => 'https://storefront.example',
            'X-Forwarded-Proto' => 'https',
        ])
        ->postJson('http://storefront.example/api/signals/collect/browser-batch', [
            'write_key' => $property->write_key,
            'events' => [[...heatmapIngestionEvent(), 'consent_token' => $token, 'idempotency_key' => 'proxy-trusted-ok']],
        ])->assertAccepted();

    expect($trusted->json('receipts.0.status'))->toBe('pending');

    $this->flushHeaders();
    $rewrittenHost = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders([
            'Origin' => 'https://storefront.example',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'storefront.example',
        ])
        ->postJson('http://127.0.0.1:8000/api/signals/collect/browser-batch', [
            'write_key' => $property->write_key,
            'events' => [[...heatmapIngestionEvent(), 'consent_token' => $token, 'idempotency_key' => 'proxy-rewritten-host']],
        ])->assertAccepted();

    expect($rewrittenHost->json('receipts.0.status'))->toBe('rejected')
        ->and($rewrittenHost->json('receipts.0.code'))->toBe('invalid_event');

    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
        return $message === 'signals.ingestion.batch'
            && ($context['rejected'] ?? 0) === 1
            && ($context['rejection_reasons'] ?? []) === ['Heatmap observation origin does not match the approved origin.'];
    })->twice();

    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
        return $message === 'signals.ingestion.batch'
            && ($context['accepted'] ?? 0) === 1
            && ($context['rejected'] ?? 0) === 0
            && ($context['rejection_reasons'] ?? null) === [];
    })->once();
});
