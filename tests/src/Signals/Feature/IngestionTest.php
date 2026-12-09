<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Contracts\ReverseGeocoderContract;
use AIArmada\Signals\Contracts\SignalLocationResolverContract;
use AIArmada\Signals\Data\GeocodingResult;
use AIArmada\Signals\Data\SessionLocation;
use AIArmada\Signals\Features\Alerts\EntryPoints\Jobs\EvaluateSignalAlertsForEvent;
use AIArmada\Signals\Features\Browser\EntryPoints\Http\TrackerScriptController;
use AIArmada\Signals\Features\Ingestion\Actions\SignalLocationResolverPipeline;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Jobs\ReverseGeocodeSessionJob;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;

uses(SignalsTestCase::class);

it('accepts identify payloads using a property write key', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Signals Owner',
        'email' => 'identify-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Identify Property',
        'slug' => 'identify-property',
        'write_key' => 'identify-write-key',
    ]);
    $property->assignOwner($owner)->save();

    $response = $this->postJson('/api/signals/collect/identify', [
        'write_key' => 'identify-write-key',
        'external_id' => 'customer-123',
        'email' => 'customer@example.com',
        'traits' => ['plan' => 'pro'],
    ]);

    $response->assertAccepted()->assertJsonPath('data.tracked_property_id', $property->id);

    $identity = SignalIdentity::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->first();

    expect($identity)->not()->toBeNull()
        ->and($identity?->external_id)->toBe('customer-123')
        ->and($identity?->owner_type)->toBe($owner->getMorphClass())
        ->and($identity?->owner_id)->toBe($owner->getKey());
});

it('accepts event payloads and creates identity and session records', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Event Owner',
        'email' => 'event-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Event Property',
        'slug' => 'event-property',
        'write_key' => 'event-write-key',
    ]);
    $property->assignOwner($owner)->save();

    $response = $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'event-write-key',
        'event_name' => 'checkout_progressed',
        'event_category' => 'conversion',
        'external_id' => 'customer-456',
        'email' => 'buyer@example.com',
        'session_identifier' => 'sess-abc',
        'path' => '/checkout/complete',
        'referrer' => 'https://google.com',
        'utm_source' => 'newsletter',
        'utm_medium' => 'email',
        'utm_campaign' => 'spring-sale',
        'utm_content' => 'hero-banner',
        'utm_term' => 'spring deals',
        'properties' => [
            'items_count' => 3,
            'first_order' => true,
            'checkout' => [
                'completed_at' => '2026-03-10T10:30:00+00:00',
            ],
        ],
    ]);

    $response->assertAccepted()->assertJsonPath('data.tracked_property_id', $property->id);

    $followUpResponse = $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'event-write-key',
        'event_name' => 'product.viewed',
        'event_category' => 'conversion',
        'external_id' => 'customer-456',
        'session_identifier' => 'sess-abc',
        'path' => '/checkout/payment',
    ]);

    $followUpResponse->assertAccepted();

    $events = SignalEvent::query()
        ->withoutOwnerScope()
        ->where('tracked_property_id', $property->id)
        ->orderBy('created_at')
        ->get();
    $event = $events->first();
    $followUpEvent = $events->last();
    $identity = SignalIdentity::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->first();
    $session = SignalSession::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->first();

    expect($event)->not()->toBeNull()
        ->and($followUpEvent)->not()->toBeNull()
        ->and($identity)->not()->toBeNull()
        ->and($session)->not()->toBeNull()
        ->and($event?->signal_identity_id)->toBe($identity?->id)
        ->and($event?->signal_session_id)->toBe($session?->id)
        ->and($followUpEvent?->signal_session_id)->toBe($session?->id)
        ->and($session?->session_identifier)->toBe('sess-abc')
        ->and($session?->referrer)->toBe('https://google.com')
        ->and($session?->utm_content)->toBe('hero-banner')
        ->and($session?->utm_term)->toBe('spring deals')
        ->and($followUpEvent?->source)->toBe('newsletter')
        ->and($followUpEvent?->medium)->toBe('email')
        ->and($followUpEvent?->campaign)->toBe('spring-sale')
        ->and($followUpEvent?->content)->toBe('hero-banner')
        ->and($followUpEvent?->term)->toBe('spring deals')
        ->and($followUpEvent?->referrer)->toBe('https://google.com')
        ->and($session?->bounced_at)->toBeNull()
        ->and($event?->revenue_minor)->toBe(0)
        ->and($event?->property_types)->toMatchArray([
            'items_count' => 'number',
            'first_order' => 'boolean',
            'checkout' => [
                'completed_at' => 'date',
            ],
        ]);
});

it('records repeated browser events independently', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Idempotent Owner',
        'email' => 'idempotent-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Idempotent Property',
        'slug' => 'idempotent-property',
        'write_key' => 'idempotent-write-key',
    ]);

    $payload = [
        'write_key' => 'idempotent-write-key',
        'event_name' => 'cart.snapshot.synced',
        'event_category' => 'cart',
        'properties' => [
            'cart_total_minor' => 12000,
        ],
    ];

    $first = $this->postJson('/api/signals/collect/browser-event', $payload);
    $second = $this->postJson('/api/signals/collect/browser-event', $payload);

    $first->assertAccepted();
    $second->assertAccepted();

    expect(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(2);
});

it('filters raw PII and non-allowlisted properties from event payloads', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Privacy Owner',
        'email' => 'privacy-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    TrackedProperty::query()->create([
        'name' => 'Privacy Property',
        'slug' => 'privacy-property',
        'write_key' => 'privacy-write-key',
    ]);

    $response = $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'privacy-write-key',
        'event_name' => 'cart.high_value.detected',
        'event_category' => 'cart',
        'properties' => [
            'cart_total_minor' => 25000,
            'email' => 'customer@example.test',
            'customer_name' => 'Sensitive Customer',
            'metadata' => ['anything' => 'goes'],
            'unknown_key' => 'not allowed',
        ],
    ]);

    $response->assertAccepted();

    $event = SignalEvent::query()->withoutOwnerScope()->firstOrFail();

    expect($event->properties)->toBe([
        'cart_total_minor' => 25000,
    ]);
});

it('queues alert evaluation when on-ingest evaluation is explicitly enabled', function (): void {
    Queue::fake();

    config()->set('signals.features.alerts.evaluate_on_ingest.enabled', true);
    config()->set('signals.features.alerts.evaluate_on_ingest.queue', true);

    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Queued Alert Owner',
        'email' => 'queued-alert-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    TrackedProperty::query()->create([
        'name' => 'Queued Alert Property',
        'slug' => 'queued-alert-property',
        'write_key' => 'queued-alert-write-key',
    ]);

    $response = $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'queued-alert-write-key',
        'event_name' => 'cart.abandoned',
        'event_category' => 'cart',
    ]);

    $response->assertAccepted();

    Queue::assertPushed(EvaluateSignalAlertsForEvent::class, function (EvaluateSignalAlertsForEvent $job): bool {
        expect($job->signalEventId)->not()->toBe('')
            ->and($job->ownerType)->toBeString()
            ->and($job->ownerId)->not()->toBeNull()
            ->and($job->ownerIsGlobal)->toBeFalse();

        return true;
    });
});

it('queues reverse geocoding with explicit owner payload context', function (): void {
    Queue::fake();

    config()->set('signals.features.geolocation.enabled', true);
    config()->set('signals.features.geolocation.reverse_geocode.enabled', true);
    config()->set('signals.features.geolocation.reverse_geocode.async', true);

    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Geo Owner',
        'email' => 'geo-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    TrackedProperty::query()->create([
        'name' => 'Geo Property',
        'slug' => 'geo-property',
        'write_key' => 'geo-write-key',
    ]);

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'geo-write-key',
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'session_identifier' => 'geo-sess-1',
    ])->assertAccepted();

    $this->postJson('/api/signals/collect/geo', [
        'write_key' => 'geo-write-key',
        'session_identifier' => 'geo-sess-1',
        'latitude' => 3.139,
        'longitude' => 101.6869,
        'accuracy' => 18,
    ])->assertAccepted();

    Queue::assertPushed(ReverseGeocodeSessionJob::class, function (ReverseGeocodeSessionJob $job): bool {
        expect($job->sessionId)->not()->toBe('')
            ->and($job->ownerType)->toBeString()
            ->and($job->ownerId)->not()->toBeNull()
            ->and($job->ownerIsGlobal)->toBeFalse();

        return true;
    });
});

it('accepts pageview payloads and records a page_view event', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Pageview Owner',
        'email' => 'pageview-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Pageview Property',
        'slug' => 'pageview-property',
        'write_key' => 'pageview-write-key',
    ]);
    $property->assignOwner($owner)->save();

    $response = $this->postJson('/api/signals/collect/pageview', [
        'write_key' => 'pageview-write-key',
        'anonymous_id' => 'anon-1',
        'session_identifier' => 'page-sess-1',
        'path' => '/pricing',
        'url' => 'https://example.test/pricing',
        'title' => 'Pricing',
        'referrer' => 'https://google.com',
    ]);

    $response->assertAccepted()->assertJsonPath('data.tracked_property_id', $property->id);

    $event = SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->first();
    $session = SignalSession::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->first();

    expect($event)->not()->toBeNull()
        ->and($session)->not()->toBeNull()
        ->and($event?->event_name)->toBe('page_view')
        ->and($event?->event_category)->toBe('page_view')
        ->and($event?->path)->toBe('/pricing')
        ->and($event?->url)->toBe('https://example.test/pricing')
        ->and($event?->properties['title'] ?? null)->toBe('Pricing')
        ->and($session?->session_identifier)->toBe('page-sess-1')
        ->and($session?->bounced_at)->not->toBeNull();
});

it('updates owner-scoped pageview sessions without an ambient owner context', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Ownerless Pageview Owner',
        'email' => 'ownerless-pageview-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Ownerless Pageview Property',
        'slug' => 'ownerless-pageview-property',
        'write_key' => 'ownerless-pageview-write-key',
    ]);
    $property->assignOwner($owner)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    $firstResponse = $this->postJson('/api/signals/collect/pageview', [
        'write_key' => 'ownerless-pageview-write-key',
        'anonymous_id' => 'anon-ownerless-page-1',
        'session_identifier' => 'ownerless-page-sess-1',
        'path' => '/login',
        'url' => 'https://admin.example.test/login',
        'title' => 'Login',
    ]);

    $secondResponse = $this->postJson('/api/signals/collect/pageview', [
        'write_key' => 'ownerless-pageview-write-key',
        'anonymous_id' => 'anon-ownerless-page-1',
        'session_identifier' => 'ownerless-page-sess-1',
        'path' => '/growth/results',
        'url' => 'https://admin.example.test/growth/results',
        'title' => 'Experiment Results',
    ]);

    $firstResponse->assertAccepted();
    $secondResponse->assertAccepted();

    $events = SignalEvent::query()
        ->withoutOwnerScope()
        ->where('tracked_property_id', $property->id)
        ->orderBy('created_at')
        ->get();
    $session = SignalSession::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->first();

    expect($events)->toHaveCount(2)
        ->and($events->every(fn (SignalEvent $event): bool => $event->owner_type === $owner->getMorphClass() && (string) $event->owner_id === (string) $owner->getKey()))->toBeTrue()
        ->and($session)->not()->toBeNull()
        ->and($session?->owner_type)->toBe($owner->getMorphClass())
        ->and((string) $session?->owner_id)->toBe((string) $owner->getKey())
        ->and($session?->exit_path)->toBe('/growth/results')
        ->and($session?->bounced_at)->toBeNull();
});

it('rejects public ingestion when the tracked property domain does not match the request', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Domain Guard Owner',
        'email' => 'domain-guard-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Domain Guard Property',
        'slug' => 'domain-guard-property',
        'write_key' => 'domain-guard-key',
        'domain' => 'example.test',
    ]);
    $property->assignOwner($owner)->save();

    $identifyResponse = $this
        ->withHeaders([
            'Origin' => 'https://evil.test',
            'Referer' => 'https://evil.test/account',
        ])
        ->postJson('/api/signals/collect/identify', [
            'write_key' => 'domain-guard-key',
            'external_id' => 'customer-789',
        ]);

    $identifyResponse
        ->assertStatus(422)
        ->assertJsonValidationErrors(['write_key']);

    $pageViewResponse = $this->postJson('/api/signals/collect/pageview', [
        'write_key' => 'domain-guard-key',
        'anonymous_id' => 'anon-domain-guard',
        'session_identifier' => 'page-sess-domain-guard',
        'path' => '/pricing',
        'url' => 'https://evil.test/pricing',
    ]);

    $pageViewResponse
        ->assertStatus(422)
        ->assertJsonValidationErrors(['write_key']);

    expect(SignalIdentity::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(SignalSession::query()->withoutOwnerScope()->count())->toBe(0);
});

it('serves a lightweight tracker script', function (): void {
    $response = $this->get('/api/signals/tracker.js');

    $response->assertOk();

    expect((string) $response->headers->get('content-type'))->toContain('application/javascript')
        ->and($response->getContent())->toContain('navigator.sendBeacon')
        ->and($response->getContent())->toContain('/collect/browser-batch')
        ->and($response->getContent())->toContain('URLSearchParams')
        ->and($response->getContent())->toContain("utm_source: marketing ? params.get('utm_source') : null")
        ->and($response->getContent())->toContain('script.dataset.writeKey')
        ->and($response->getContent())->toContain('data.consent_revision = consentRevision');
});

it('uses the configured tracker filename when deriving the pageview endpoint', function (): void {
    config()->set('signals.http.tracker_script', 'pulse.min.js');

    $response = app(TrackerScriptController::class)->__invoke(Request::create('/api/signals/pulse.min.js', 'GET'));

    expect($response->getContent())->toContain('/pulse\\.min\\.js$')
        ->and($response->getContent())->not()->toContain('/tracker\\.js$')
        ->and($response->getContent())->toContain('/collect/browser-batch');
});

it('rolls back reverse geocoding when an enrichment resolver fails and allows retry', function (): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Location Retry',
        'slug' => 'location-retry',
        'write_key' => 'location-retry-key',
    ]);
    config()->set('signals.features.geolocation.enabled', true);
    config()->set('signals.features.geolocation.reverse_geocode.enabled', true);
    app(ConsentTokenResolver::class)->resolve($property->id, []);
    $consent = SignalConsent::query()->where('tracked_property_id', $property->id)->firstOrFail();

    $session = SignalSession::query()->create([
        'tracked_property_id' => $property->id,
        'consent_id' => $consent->id,
        'geolocation_captured_at' => now(),
        'session_identifier' => 'location-retry-session',
        'started_at' => now(),
        'latitude' => 3.139,
        'longitude' => 101.6869,
    ]);

    $pipeline = new SignalLocationResolverPipeline;
    $pipeline->registerGeocoder(new class implements ReverseGeocoderContract
    {
        public function reverseGeocode(float $latitude, float $longitude): ?GeocodingResult
        {
            return new GeocodingResult('MY', 'Malaysia', 'Kuala Lumpur', 'Kuala Lumpur', null, null);
        }

        public function getProviderName(): string
        {
            return 'test';
        }
    });
    $resolver = new class implements SignalLocationResolverContract
    {
        public int $calls = 0;

        public function resolve(SessionLocation $location): void
        {
            $this->calls++;

            if ($this->calls === 1) {
                throw new RuntimeException('enrichment failed');
            }
        }
    };
    $pipeline->registerResolver($resolver);

    expect(fn () => $pipeline->run($session))->toThrow(RuntimeException::class, 'enrichment failed')
        ->and($session->fresh()->reverse_geocoded_at)->toBeNull()
        ->and($session->fresh()->resolved_country_code)->toBeNull();

    $pipeline->run($session->fresh());
    expect($session->fresh()->reverse_geocoded_at)->not->toBeNull()
        ->and($session->fresh()->resolved_country_code)->toBe('MY')
        ->and($resolver->calls)->toBe(2);

    $pipeline->run($session->fresh());
    expect($resolver->calls)->toBe(2);
});
