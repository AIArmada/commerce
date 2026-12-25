<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\BrowserConsentTestCase;
use AIArmada\Signals\Features\Browser\Support\BrowserConsentConfig;
use AIArmada\Signals\Features\Browser\Support\TrackerBundleCache;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\BrowserConsentCookie;
use AIArmada\Signals\Features\Ingestion\Api\ConsentDecisionContext;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPostureRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsentEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\Process;

uses(BrowserConsentTestCase::class);

it('requires a deliberate first-party consent choice via action and purposes and stops browser batches after withdrawal', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'Consent preferences', 'slug' => 'consent-preferences']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    $cookieName = BrowserConsentCookie::nameFor($property->id);
    $this->app['router']->middleware('web')->get('/consent-test-page', static fn () => response(Blade::render('<html><body>@signalsTracker</body></html>')));

    $this->get('/signals/privacy')
        ->assertOk()
        ->assertSee('Analytics are currently not allowed.')
        ->assertCookieMissing($cookieName)
        ->assertDontSee('signals:consent-updated', false);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $this->get('/consent-test-page')->assertOk()->assertDontSee('data-signals-tracker', false);
        $consentTable = (new SignalConsent)->getTable();
        expect(collect(DB::getQueryLog())->pluck('query')->filter(static fn (string $query): bool => str_contains($query, $consentTable)))->toBeEmpty();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $this->post('/signals/privacy', ['action' => 'reject_all'])
        ->assertRedirect(route('signals.consent.show'))
        ->assertCookieMissing($cookieName);
    expect(SignalConsent::query()->count())->toBe(0);

    $response = $this->post('/signals/privacy', ['action' => 'accept_all'])
        ->assertRedirect(route('signals.consent.show'))
        ->assertCookie($cookieName);
    $cookie = $response->getCookie($cookieName);
    expect($cookie)->not->toBeNull();
    $value = $cookie->getValue();
    $grant = SignalConsent::query()->sole();
    expect($grant->purposes)->toBe(['analytics'])
        ->and($grant->decision_method)->toBe('browser_consent_gate')
        ->and($grant->legal_basis)->toBe('consent');

    $sync = session('signals_consent_sync');
    expect($sync)->toBe([
        'writeKey' => $property->write_key,
        'action' => 'accept_all',
        'consentRevision' => $grant->revision(),
        'purposes' => ['analytics'],
    ]);
    expect(json_encode($sync))->not->toContain($value);

    $redirected = $this->withCookie($cookieName, $value)->get('/signals/privacy')
        ->assertOk()
        ->assertSee('Analytics are currently allowed.')
        ->assertSee('signals:consent-updated', false)
        ->assertDontSee($value, false);
    expect($redirected->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    $page = $this->withCookie($cookieName, $value)->get('/consent-test-page')
        ->assertOk()
        ->assertSee('data-signals-tracker="1"', false)
        ->assertSee('data-gpc-mode="suppress_implicit"', false)
        ->assertSee('data-granted-purposes="[&quot;analytics&quot;]"', false);
    expect($page->getContent())->not->toContain($value);

    $event = ['event_name' => 'custom.consent_preference', 'idempotency_key' => 'consent-preference-1', 'consent_revision' => $grant->revision()];
    $this->withCredentials()->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$event]])
        ->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending');

    $this->post('/signals/privacy', ['action' => 'reject_all'])
        ->assertRedirect(route('signals.consent.show'))
        ->assertCookieExpired($cookieName);
    expect($grant->fresh()->status)->toBe('withdrawn')
        ->and(SignalInbox::query()->sole()->status)->toBe('discarded')
        ->and(session('signals_consent_sync'))->toBe([
            'writeKey' => $property->write_key,
            'action' => 'reject_all',
            'consentRevision' => null,
            'purposes' => [],
        ]);

    $this->withCredentials()->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [[...$event, 'idempotency_key' => 'consent-preference-2']]])
        ->assertAccepted()
        ->assertJsonPath('receipts.0.code', 'consent_denied');
    $this->get('/consent-test-page')->assertOk()->assertDontSee('data-signals-tracker', false);
});

it('rejects the legacy decision payload and tampered, unknown, duplicate, or disabled purposes with 422', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'Validation property', 'slug' => 'validation-property']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.integrations.browser.consent.purposes', ['analytics', 'marketing', 'precise_location']);
    config()->set('signals.features.privacy.purposes.precise_location', 'disabled');

    $this->postJson('/signals/privacy', ['decision' => 'allow'])->assertUnprocessable()->assertJsonValidationErrors(['action']);
    $this->postJson('/signals/privacy', ['decision' => 'deny'])->assertUnprocessable()->assertJsonValidationErrors(['action']);
    $this->postJson('/signals/privacy', ['action' => 'save', 'purposes' => ['unknown']])->assertUnprocessable()->assertJsonValidationErrors(['purposes.0']);
    $this->postJson('/signals/privacy', ['action' => 'save', 'purposes' => ['experience_recording']])->assertUnprocessable()->assertJsonValidationErrors(['purposes.0']);
    $this->postJson('/signals/privacy', ['action' => 'save', 'purposes' => ['precise_location']])->assertUnprocessable()->assertJsonValidationErrors(['purposes.0']);
    $this->postJson('/signals/privacy', ['action' => 'save', 'purposes' => ['analytics', 'analytics']])->assertUnprocessable();
    $this->postJson('/signals/privacy', ['action' => 'accept_all', 'purposes' => ['bogus']])->assertUnprocessable();

    expect(SignalConsent::query()->count())->toBe(0);

    $this->get('/signals/privacy')
        ->assertOk()
        ->assertSee('value="analytics"', false)
        ->assertSee('value="marketing"', false)
        ->assertDontSee('value="precise_location"', false);
});

it('supports hybrid baseline mode and granting optional purposes without forcing analytics', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'Hybrid property', 'slug' => 'hybrid-property']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    config()->set('signals.integrations.browser.consent.purposes', ['marketing', 'experience_recording']);
    $cookieName = BrowserConsentCookie::nameFor($property->id);

    $this->get('/signals/privacy')
        ->assertOk()
        ->assertSee('Anonymous baseline analytics are active')
        ->assertSee('Baseline anonymous analytics are currently active.')
        ->assertSee('value="marketing"', false)
        ->assertSee('value="experience_recording"', false)
        ->assertDontSee('value="analytics"', false);

    $response = $this->post('/signals/privacy', ['action' => 'save', 'purposes' => ['marketing']])
        ->assertRedirect(route('signals.consent.show'))
        ->assertCookie($cookieName);
    $cookie = $response->getCookie($cookieName);
    $grant = SignalConsent::query()->sole();
    expect($grant->purposes)->toBe(['marketing']);

    $this->withCookie($cookieName, $cookie->getValue())
        ->post('/signals/privacy', ['action' => 'save', 'purposes' => []])
        ->assertRedirect(route('signals.consent.show'))
        ->assertCookieExpired($cookieName);

    expect($grant->fresh()->status)->toBe('withdrawn')
        ->and(session('signals_consent_sync.consentRevision'))->toBeNull()
        ->and(session('signals_consent_sync.purposes'))->toBe([]);
});

it('surfaces reconsent notice on policy version mismatch or expired grant and persists updated decision context', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'Reconsent property', 'slug' => 'reconsent-property']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.features.privacy.policy_version', '2026-01');
    $cookieName = BrowserConsentCookie::nameFor($property->id);

    $first = $this->post('/signals/privacy', ['action' => 'accept_all'])->assertCookie($cookieName);
    $firstCookie = $first->getCookie($cookieName);
    $grant = SignalConsent::query()->sole();
    expect($grant->policy_version)->toBe('2026-01')
        ->and($grant->decision_method)->toBe('browser_consent_gate');

    config()->set('signals.features.privacy.policy_version', '2026-02');
    $this->withCookie($cookieName, $firstCookie->getValue())
        ->get('/signals/privacy')
        ->assertOk()
        ->assertSee('Our privacy policy has been updated.')
        ->assertSee('Analytics are currently not allowed.');

    $second = $this->withCookie($cookieName, $firstCookie->getValue())
        ->post('/signals/privacy', ['action' => 'save', 'purposes' => ['analytics']])
        ->assertCookie($cookieName);
    expect($second->getCookie($cookieName))->not->toBeNull();
    expect($grant->fresh()->policy_version)->toBe('2026-02')
        ->and(SignalConsentEvent::query()->where('event_type', 'updated')->count())->toBe(1);

    $subject = bin2hex(random_bytes(32));
    $expiringToken = app(ManageSignalConsent::class)->grant(
        $property->id,
        $subject,
        ['analytics'],
        CarbonImmutable::now()->addMinute(),
        new ConsentDecisionContext(policyVersion: '2026-02', method: 'browser_consent_gate'),
    );
    $expiringCookie = new BrowserConsentCookie($property->id, $subject, $expiringToken);
    $this->travel(2)->minutes();
    $this->withCookie($cookieName, $expiringCookie->value())
        ->get('/signals/privacy')
        ->assertOk()
        ->assertSee('Our privacy policy has been updated.');
});

it('applies custom cookie settings, copy overrides, policy url, safe return url, and csp nonce', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'Custom gate', 'slug' => 'custom-gate']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.integrations.browser.consent.expiry_days', 45);
    config()->set('signals.integrations.browser.consent.max_expiry_days', 30);
    config()->set('signals.integrations.browser.consent.policy_url', 'https://example.test/privacy');
    config()->set('signals.integrations.browser.consent.return_url', '/shop');
    config()->set('signals.integrations.browser.consent.cookie', [
        'name_prefix' => 'custom_sig_',
        'path' => '/app',
        'domain' => 'example.test',
        'secure' => false,
        'same_site' => 'none',
    ]);
    config()->set('signals.integrations.browser.consent.csp_nonce', static fn (): string => 'nonce-xyz-123');
    config()->set('signals.integrations.browser.consent.copy', [
        'title' => 'Your Privacy Choices',
        'save_label' => 'Save my settings',
        'purposes' => [
            'analytics' => [
                'label' => 'Site metrics',
                'description' => 'Basic usage counts.',
            ],
        ],
    ]);

    $cookieName = BrowserConsentCookie::nameFor($property->id);
    expect($cookieName)->toStartWith('custom_sig_');

    $this->get('/signals/privacy')
        ->assertOk()
        ->assertSee('Your Privacy Choices')
        ->assertSee('Save my settings')
        ->assertSee('Site metrics')
        ->assertSee('Basic usage counts.')
        ->assertSee('https://example.test/privacy')
        ->assertSee('target="_blank" rel="noopener noreferrer"', false)
        ->assertSee('href="/shop"', false);

    $response = $this->post('/signals/privacy', ['action' => 'accept_all'])->assertCookie($cookieName);
    $cookie = $response->getCookie($cookieName);
    expect($cookie->getPath())->toBe('/app')
        ->and($cookie->getDomain())->toBe('example.test')
        ->and($cookie->getSameSite())->toBe('none')
        ->and($cookie->isSecure())->toBeTrue();

    $this->get('/signals/privacy')
        ->assertOk()
        ->assertSee('<script nonce="nonce-xyz-123">', false);

    $grant = SignalConsent::query()->sole();
    expect($grant->expires_at->lessThanOrEqualTo(CarbonImmutable::now()->addDays(30)->addMinute()))->toBeTrue();

    foreach (['//evil.test/phish', 'https://evil.test/out', 'javascript:alert(1)'] as $unsafeReturn) {
        config()->set('signals.integrations.browser.consent.return_url', $unsafeReturn);
        $this->get('/signals/privacy')->assertOk()->assertSee('href="/"', false);
    }

    foreach (['//evil.test/policy', 'javascript:alert(1)'] as $unsafePolicy) {
        config()->set('signals.integrations.browser.consent.policy_url', $unsafePolicy);
        $this->get('/signals/privacy')->assertOk()->assertDontSee('target="_blank"', false);
    }

    config()->set('signals.integrations.browser.consent.route_prefix', '//../bad prefix!');
    expect(BrowserConsentConfig::routePrefix())->toBe('signals/privacy');
});

it('keeps consent preferences and withdrawal isolated between properties on the same host', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $first = TrackedProperty::query()->create(['name' => 'First property', 'slug' => 'first-property']);
    $second = TrackedProperty::query()->create(['name' => 'Second property', 'slug' => 'second-property']);
    $firstName = BrowserConsentCookie::nameFor($first->id);
    $secondName = BrowserConsentCookie::nameFor($second->id);
    config()->set('signals.integrations.browser.tracked_property.slug', $first->slug);
    $response = $this->post('/signals/privacy', ['action' => 'accept_all'])->assertCookie($firstName);
    $firstCookie = $response->getCookie($firstName);
    expect($firstCookie)->not->toBeNull();
    $this->withCookie($firstName, $firstCookie->getValue());

    config()->set('signals.integrations.browser.tracked_property.slug', $second->slug);
    $this->get('/signals/privacy')->assertOk()->assertSee('not allowed');
    $response = $this->post('/signals/privacy', ['action' => 'accept_all'])->assertCookie($secondName)->assertCookieMissing($firstName);
    $secondCookie = $response->getCookie($secondName);
    expect($secondCookie)->not->toBeNull();
    $this->withCookie($secondName, $secondCookie->getValue());
    $this->post('/signals/privacy', ['action' => 'reject_all'])->assertCookieExpired($secondName)->assertCookieMissing($firstName);

    config()->set('signals.integrations.browser.tracked_property.slug', $first->slug);
    $this->get('/signals/privacy')->assertOk()->assertSee('currently allowed');
    expect(SignalConsent::query()->where('tracked_property_id', $first->id)->sole()->status)->toBe('granted')
        ->and(SignalConsent::query()->where('tracked_property_id', $second->id)->sole()->status)->toBe('withdrawn');
});

it('supports explicit consent on a global property when owner scoping is disabled', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $owned = TrackedProperty::query()->create(['name' => 'Owned property', 'slug' => 'owned-property']);
    config()->set('signals.owner.enabled', false);
    $property = TrackedProperty::query()->create(['name' => 'Global property', 'slug' => 'global-property']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    $cookieName = BrowserConsentCookie::nameFor($property->id);
    $this->app['router']->middleware('web')->get('/global-consent-test-page', static fn () => response(Blade::render('<html><body>@signalsTracker</body></html>')));

    expect($property->owner_id)->toBeNull();
    expect(fn () => SignalOwnershipGuard::findPropertyOrFail($owned->id, null))
        ->toThrow(AuthorizationException::class);

    $this->get('/global-consent-test-page')->assertOk()->assertDontSee('data-signals-tracker', false);
    $response = $this->post('/signals/privacy', ['action' => 'accept_all'])->assertRedirect(route('signals.consent.show'))->assertCookie($cookieName);
    $cookie = $response->getCookie($cookieName);
    expect($cookie)->not->toBeNull();
    $this->withCookie($cookieName, $cookie->getValue())->get('/global-consent-test-page')->assertOk()->assertSee('data-signals-tracker', false);
    $this->post('/signals/privacy', ['action' => 'reject_all'])->assertRedirect(route('signals.consent.show'))->assertCookieExpired($cookieName);
    expect(SignalConsent::query()->sole()->status)->toBe('withdrawn');
    $this->get('/global-consent-test-page')->assertOk()->assertDontSee('data-signals-tracker', false);
});

it('rejects invalid explicit property configuration instead of granting consent on the configured slug', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'Consent fallback', 'slug' => 'consent-fallback']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);

    foreach (['not-a-uuid', '', 123, []] as $invalidId) {
        config()->set('signals.integrations.browser.tracked_property.id', $invalidId);

        $this->get('/signals/privacy')->assertNotFound();
        $this->post('/signals/privacy', ['action' => 'accept_all'])->assertNotFound();
        expect(SignalConsent::query()->count())->toBe(0);
    }

    config()->set('signals.integrations.browser.tracked_property.id', $property->id);
    $this->post('/signals/privacy', ['action' => 'accept_all'])->assertCookie(BrowserConsentCookie::nameFor($property->id));
    expect(SignalConsent::query()->sole()->tracked_property_id)->toBe($property->id);
});

it('keeps EncryptCookies unconditionally registered on all five browser collect routes', function (): void {
    $routeNames = [
        'signals.collect.identify',
        'signals.collect.browser-batch',
        'signals.collect.browser-event',
        'signals.collect.pageview',
        'signals.collect.geo',
    ];

    foreach ($routeNames as $name) {
        $route = Route::getRoutes()->getByName($name);
        expect($route)->not->toBeNull()
            ->and($route->gatherMiddleware())->toContain(EncryptCookies::class);
    }
});

it('hides tracker capabilities for hard-disabled purposes even when the features are enabled', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'Disabled capabilities', 'slug' => 'disabled-capabilities']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.geolocation.enabled', true);
    config()->set('signals.features.geolocation.enabled', true);
    config()->set('signals.integrations.browser.identify.enabled', true);
    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    config()->set('signals.features.privacy.purposes.experience_recording', 'disabled');
    config()->set('signals.features.privacy.purposes.precise_location', 'disabled');
    config()->set('signals.features.privacy.purposes.identity_linkage', 'disabled');
    $this->app['router']->middleware('web')->get('/disabled-capabilities-page', static fn () => response(Blade::render('<html><body>@signalsTracker</body></html>')));

    $this->get('/disabled-capabilities-page')
        ->assertOk()
        ->assertSee('data-heatmaps-available="false"', false)
        ->assertSee('data-geolocation-available="false"', false)
        ->assertSee('data-identify-available="false"', false)
        ->assertSee('data-enable-heatmaps="false"', false)
        ->assertSee('data-enable-geolocation="false"', false)
        ->assertDontSee('data-external-id=', false);
});

it('emits gpc and granted purpose attributes without leaking credentials on tracker markup', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'Markup GPC', 'slug' => 'markup-gpc']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    config()->set('signals.features.privacy.browser_signals.gpc_mode', 'override_all');
    config()->set('signals.features.privacy.browser_signals.gpc_suppressed_purposes', ['marketing', 'experience_recording']);
    config()->set('signals.integrations.browser.consent.purposes', ['marketing', 'experience_recording']);
    $this->app['router']->middleware('web')->get('/gpc-markup-page', static fn () => response(Blade::render('<html><body>@signalsTracker</body></html>')));

    $this->get('/gpc-markup-page')
        ->assertOk()
        ->assertSee('data-gpc-mode="override_all"', false)
        ->assertSee('data-gpc-suppressed-purposes="[&quot;marketing&quot;,&quot;experience_recording&quot;]"', false)
        ->assertDontSee('data-granted-purposes=', false);

    $cookieName = BrowserConsentCookie::nameFor($property->id);
    $grantResponse = $this->post('/signals/privacy', ['action' => 'save', 'purposes' => ['marketing']])->assertCookie($cookieName);
    $cookieValue = $grantResponse->getCookie($cookieName)->getValue();

    $this->withCookie($cookieName, $cookieValue)
        ->get('/gpc-markup-page')
        ->assertOk()
        ->assertSee('data-granted-purposes="[&quot;marketing&quot;]"', false)
        ->assertSee('data-enable-marketing="true"', false)
        ->assertDontSee($cookieValue, false);

    $this->withCookie($cookieName, $cookieValue)
        ->withHeader('Sec-GPC', '1')
        ->get('/gpc-markup-page')
        ->assertOk()
        ->assertSee('data-granted-purposes="[]"', false)
        ->assertSee('data-enable-marketing="false"', false);
});

it('reports invalid consent gate configuration errors through privacy posture', function (): void {
    config()->set('signals.integrations.browser.consent.route_prefix', '../bad');
    config()->set('signals.integrations.browser.consent.max_expiry_days', 900);
    config()->set('signals.integrations.browser.consent.expiry_days', 500);
    config()->set('signals.integrations.browser.consent.purposes', ['unknown']);
    config()->set('signals.integrations.browser.consent.cookie.name_prefix', 'bad prefix;');
    config()->set('signals.integrations.browser.consent.cookie.path', 'relative');
    config()->set('signals.integrations.browser.consent.cookie.same_site', 'invalid');
    config()->set('signals.integrations.browser.consent.policy_url', 'javascript:alert(1)');
    config()->set('signals.integrations.browser.consent.return_url', '//evil.test');

    $errors = app(PrivacyPostureRead::class)->current()->errors;
    expect($errors)->toHaveCount(9);
});

it('handles dynamic consent, null revision baseline, withdrawal, cross-tab sync, and client GPC in bundled tracker.js', function (): void {
    $bundle = app(TrackerBundleCache::class)->resolve()['script'];
    $js = <<<'JS'
const assert = require('node:assert/strict');
const vm = require('node:vm');

let seed = 1;
function makeHarness(dataset, opts = {}) {
  const winListeners = {};
  const docListeners = {};
  const storage = new Map();
  const sent = [];
  const channels = opts.channels || [];
  const dispatched = [];
  const harnessSeed = seed++;
  let counter = 0;

  class FakeBroadcastChannel {
    constructor(name) {
      this.name = name;
      this.onmessage = null;
      this.closed = false;
      channels.push(this);
    }
    postMessage(data) {
      for (const ch of channels) {
        if (ch !== this && ch.name === this.name && !ch.closed && typeof ch.onmessage === 'function') {
          ch.onmessage({ data });
        }
      }
    }
    close() { this.closed = true; }
  }

  const fakeLocalStorage = {
    setItem(k, v) {
      if (opts.onLocalStorageSet) opts.onLocalStorageSet(k, v);
    },
    removeItem() {}
  };

  const fakeSessionStorage = {
    get length() { return storage.size; },
    key(i) { return Array.from(storage.keys())[i] || null; },
    getItem(k) { return storage.has(k) ? storage.get(k) : null; },
    setItem(k, v) { storage.set(k, v); },
    removeItem(k) { storage.delete(k); }
  };

  const heatmapPage = opts.heatmapPage || null;
  const scriptEl = {
    dataset: Object.assign({
      writeKey: 'wk_test',
      identifierStrategy: 'cookie',
      anonymousId: 'sigv_1',
      sessionId: 'sigs_1',
      sessionStartedAt: '2026-01-01T00:00:00.000Z',
      batchEndpoint: 'https://example.test/api/signals/collect/browser-batch',
      identifyEndpoint: 'https://example.test/api/signals/collect/identify',
      geoEndpoint: 'https://example.test/api/signals/collect/geo',
      enableEngagement: 'false',
      enableHeatmaps: 'false',
      enableMarketing: 'false',
      enableGeolocation: 'false',
      enablePerformance: 'false',
      heatmapConfig: JSON.stringify({ sampling_percent: 100, pages: [{ origin: 'https://example.test', path: '/page', page_version: 'v1' }] }),
      heatmapsAvailable: 'false',
      geolocationAvailable: 'false',
      identifyAvailable: 'false',
      analyticsBaseline: 'false',
      inlineTracking: 'false',
      gpcMode: 'suppress_implicit',
      gpcSuppressedPurposes: JSON.stringify(['marketing', 'identity_linkage', 'precise_location', 'experience_recording'])
    }, dataset),
    src: 'https://example.test/api/signals/tracker.js'
  };

  class FakeElement {
    closest() { return null; }
  }

  const doc = {
    currentScript: scriptEl,
    visibilityState: 'visible',
    referrer: opts.referrer || '',
    documentElement: { scrollHeight: 1000 },
    addEventListener(type, fn) { (docListeners[type] ||= []).push(fn); },
    removeEventListener(type, fn) { docListeners[type] = (docListeners[type] || []).filter(f => f !== fn); },
    querySelector(sel) { return sel === '[data-signals-heatmap-version]' ? heatmapPage : null; },
    querySelectorAll() { return []; }
  };

  const win = {
    location: { href: 'https://example.test/page?utm_source=promo', origin: 'https://example.test', pathname: '/page', search: '?utm_source=promo' },
    document: doc,
    history: { pushState() {}, replaceState() {} },
    navigator: {
      userAgent: 'Mozilla/5.0',
      globalPrivacyControl: !!opts.gpc,
      sendBeacon: null,
      geolocation: {
        getCurrentPosition() {
          if (opts.onGeolocationPrompt) opts.onGeolocationPrompt();
        }
      }
    },
    performance: { now: () => 1000, getEntriesByType: () => [] },
    localStorage: fakeLocalStorage,
    sessionStorage: fakeSessionStorage,
    BroadcastChannel: FakeBroadcastChannel,
    crypto: {
      getRandomValues(arr) {
        for (let i = 0; i < arr.length; i++) arr[i] = (harnessSeed * 31 + counter++ + i) & 255;
        return arr;
      }
    },
    setTimeout() { return 1; },
    clearTimeout() {},
    setInterval() { return 2; },
    clearInterval() {},
    requestAnimationFrame(fn) { fn(); },
    fetch(url, init) {
      sent.push({ url, body: init && init.body ? JSON.parse(init.body) : null });
      return Promise.resolve({ ok: true, status: 202, json: () => Promise.resolve({ receipts: [] }) });
    },
    addEventListener(type, fn) { (winListeners[type] ||= []).push(fn); },
    removeEventListener(type, fn) { winListeners[type] = (winListeners[type] || []).filter(f => f !== fn); },
    dispatchEvent(ev) {
      dispatched.push(ev.type);
      for (const fn of (winListeners[ev.type] || [])) fn(ev);
    },
    innerWidth: 1200,
    innerHeight: 800,
    scrollY: 0,
    Event: class { constructor(type, init) { this.type = type; this.detail = init && init.detail; } },
    CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init && init.detail; } },
    Element: FakeElement,
    HTMLAnchorElement: class {},
    HTMLFormElement: class {},
    HTMLElement: class {},
    URL,
    URLSearchParams,
    Blob,
    AbortController
  };
  win.window = win;

  vm.runInNewContext(process.env.SIGNALS_BUNDLE, win);
  return { win, doc, docListeners, storage, sent, dispatched, winListeners, channels, FakeElement };
}

(async () => {
  const sharedChannels = [];
  const tabA = makeHarness({
    consentRevision: 'rev_initial',
    enableMarketing: 'false',
    analyticsBaseline: 'true'
  }, { channels: sharedChannels, referrer: 'https://ads.example.test/landing' });
  const tabB = makeHarness({
    consentRevision: 'rev_initial',
    analyticsBaseline: 'true'
  }, { channels: sharedChannels });

  tabA.storage.set('signals:identified:wk_test:u1', 'sigv_1');
  assert.equal(tabA.win.Signals.track('custom.before', {}), true);

  assert.equal(tabA.win.Signals.updateConsent({
    action: 'save',
    consentRevision: null,
    purposes: []
  }), true);
  tabA.win.dispatchEvent(new tabA.win.Event('pagehide'));
  await Promise.resolve();
  assert.ok(tabA.sent.length >= 1);
  for (const req of tabA.sent) {
    for (const ev of req.body.events) {
      assert.equal('consent_revision' in ev, false);
      assert.equal(ev.utm_source, null);
      assert.equal(ev.referrer, null);
    }
  }

  tabA.sent.length = 0;
  assert.equal(tabA.win.Signals.updateConsent({
    action: 'accept_all',
    consentRevision: 'rev_new',
    purposes: ['analytics', 'marketing']
  }), true);
  tabA.win.dispatchEvent(new tabA.win.Event('pagehide'));
  await Promise.resolve();
  const marketingEvent = tabA.sent[0].body.events.find(ev => ev.event_name === 'page_view');
  assert.equal(marketingEvent.consent_revision, 'rev_new');
  assert.equal(marketingEvent.utm_source, 'promo');
  assert.equal(marketingEvent.referrer, 'https://ads.example.test');

  assert.equal(tabA.win.Signals.withdrawConsent(), true);
  assert.equal(tabA.storage.size, 0);
  assert.ok(tabA.dispatched.includes('signals:consent-withdrawn'));
  assert.ok(tabB.dispatched.includes('signals:consent-withdrawn'));
  assert.equal(tabA.win.Signals.track('custom.after', {}), false);
  assert.equal(tabB.win.Signals.track('custom.after', {}), false);

  const tabC = makeHarness({ consentRevision: 'rev_c' });
  const ping = JSON.stringify({
    type: 'signals:consent-updated',
    action: 'reject_all',
    consentRevision: null,
    purposes: [],
    timestamp: 42
  });
  for (const fn of tabC.winListeners.storage) {
    fn({ key: 'signals:consent-ping:wk_test', newValue: ping });
    fn({ key: 'signals:consent-ping:wk_test', newValue: ping });
  }
  assert.equal(tabC.dispatched.filter(t => t === 'signals:consent-withdrawn').length, 1);

  const heatmapNode = {
    isConnected: true,
    dataset: { signalsHeatmapVersion: 'v1' },
    closest() { return null; },
    getAttribute(name) { return name === 'data-signals-heatmap-version' ? 'v1' : null; },
    contains() { return true; },
    getBoundingClientRect() { return { top: 0, height: 2000 }; }
  };
  const tabHeat = makeHarness({
    consentRevision: 'rev_h',
    heatmapsAvailable: 'true',
    enableHeatmaps: 'true'
  }, { heatmapPage: heatmapNode });
  tabHeat.win.Signals.updateConsent({ action: 'save', consentRevision: 'rev_h2', purposes: ['analytics', 'experience_recording'] });
  tabHeat.win.dispatchEvent(new tabHeat.win.CustomEvent('signals:consent-granted', {
    detail: { action: 'save', consentRevision: 'rev_h3', purposes: ['analytics', 'experience_recording'] }
  }));
  const clickTarget = new tabHeat.FakeElement();
  tabHeat.sent.length = 0;
  for (const fn of (tabHeat.docListeners.click || [])) {
    fn({ target: clickTarget, isTrusted: true, button: 0, clientX: 100, clientY: 100 });
  }
  tabHeat.win.dispatchEvent(new tabHeat.win.Event('pagehide'));
  await Promise.resolve();
  const heatEvents = tabHeat.sent.flatMap(r => r.body.events);
  const heatmapPoints = heatEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.point');
  assert.equal(heatmapPoints.length, 1);
  assert.equal(heatmapPoints[0].properties.page_version, 'v1');
  assert.equal(heatmapPoints[0].properties.viewport_bucket, 'desktop');
  assert.equal(heatmapPoints[0].properties.viewport_width, 1200);
  assert.equal(heatmapPoints[0].properties.viewport_height, 800);
  assert.equal(heatmapPoints[0].properties.document_width, 1200);
  assert.equal(heatmapPoints[0].properties.document_height, 1000);
  assert.equal(heatmapPoints[0].properties.scroll_x, 0);
  assert.equal(heatmapPoints[0].properties.scroll_y, 0);
  assert.equal(heatmapPoints[0].properties.x_bp, 833);
  assert.equal(heatmapPoints[0].properties.y_bp, 1000);
  assert.equal(heatmapPoints[0].properties.rage, false);
  assert.equal(heatmapPoints[0].properties.dead, false);
  assert.match(heatmapPoints[0].properties.view_id, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
  const heatmapReaches = heatEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.reach');
  assert.ok(heatmapReaches.length >= 1);
  assert.equal(heatmapReaches[0].properties.page_version, 'v1');
  assert.equal(heatmapReaches[0].properties.reach_bp, 8000);
  assert.ok(heatmapReaches.some(ev => ev.properties.view_id === heatmapPoints[0].properties.view_id));
  assert.equal(heatEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap_click').length, 0);

  const tabScroll = makeHarness({
    consentRevision: 'rev_scroll',
    analyticsBaseline: 'true',
    enableEngagement: 'true',
    heatmapsAvailable: 'false',
    enableHeatmaps: 'false'
  }, { heatmapPage: heatmapNode });
  tabScroll.sent.length = 0;
  tabScroll.win.scrollY = 0;
  for (const fn of (tabScroll.winListeners.scroll || [])) {
    fn({});
  }
  tabScroll.win.dispatchEvent(new tabScroll.win.Event('pagehide'));
  await Promise.resolve();
  const scrollEvents = tabScroll.sent.flatMap(r => r.body.events);
  const depthEvents = scrollEvents.filter(ev => ev.event_name === 'custom.engagement.scroll');
  assert.ok(depthEvents.length >= 1);
  for (const ev of depthEvents) {
    assert.deepEqual(Object.keys(ev.properties), ['depth_percent']);
    assert.ok([25, 50, 75, 100].includes(ev.properties.depth_percent));
  }
  assert.equal(scrollEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.point').length, 0);
  assert.equal(scrollEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.reach').length, 0);

  const tabHeatWithdraw = makeHarness({
    consentRevision: 'rev_hw',
    heatmapsAvailable: 'true',
    enableHeatmaps: 'true',
    grantedPurposes: JSON.stringify(['analytics', 'experience_recording'])
  }, { heatmapPage: heatmapNode });
  tabHeatWithdraw.sent.length = 0;
  for (const fn of (tabHeatWithdraw.docListeners.click || [])) {
    fn({ target: new tabHeatWithdraw.FakeElement(), isTrusted: true, button: 0, clientX: 100, clientY: 100 });
  }
  assert.equal(tabHeatWithdraw.win.Signals.withdrawConsent(), true);
  tabHeatWithdraw.win.dispatchEvent(new tabHeatWithdraw.win.Event('pagehide'));
  await Promise.resolve();
  const withdrawEvents = tabHeatWithdraw.sent.flatMap(r => r.body.events);
  assert.equal(withdrawEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.point').length, 0);
  assert.equal(withdrawEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.reach').length, 0);
  assert.equal(withdrawEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap_click').length, 0);
  assert.equal(tabHeatWithdraw.win.Signals.track('custom.after_heat_withdraw', {}), false);

  const gpcSuppress = makeHarness({
    enableMarketing: 'true',
    grantedPurposes: JSON.stringify(['marketing'])
  }, { gpc: true });
  assert.equal(gpcSuppress.win.Signals.track('custom.gpc_explicit', {}), true);

  const gpcOverride = makeHarness({
    gpcMode: 'override_all',
    gpcSuppressedPurposes: JSON.stringify(['analytics', 'marketing']),
    grantedPurposes: JSON.stringify(['analytics', 'marketing'])
  }, { gpc: true });
  assert.equal(gpcOverride.win.Signals.track('custom.gpc_blocked', {}), false);

  const gpcIgnore = makeHarness({
    gpcMode: 'ignore',
    gpcSuppressedPurposes: JSON.stringify(['analytics', 'marketing'])
  }, { gpc: true });
  assert.equal(gpcIgnore.win.Signals.track('custom.gpc_ignored', {}), true);

  const tabHeatGpcImplicit = makeHarness({
    consentRevision: 'rev_hg_i',
    heatmapsAvailable: 'true',
    enableHeatmaps: 'true',
    grantedPurposes: JSON.stringify(['analytics', 'experience_recording'])
  }, { gpc: true, heatmapPage: heatmapNode });
  tabHeatGpcImplicit.sent.length = 0;
  for (const fn of (tabHeatGpcImplicit.docListeners.click || [])) {
    fn({ target: new tabHeatGpcImplicit.FakeElement(), isTrusted: true, button: 0, clientX: 100, clientY: 100 });
  }
  tabHeatGpcImplicit.win.dispatchEvent(new tabHeatGpcImplicit.win.Event('pagehide'));
  await Promise.resolve();
  const gpcImplicitEvents = tabHeatGpcImplicit.sent.flatMap(r => r.body.events);
  assert.equal(gpcImplicitEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.point').length, 1);
  assert.ok(gpcImplicitEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.reach').length >= 1);

  const tabHeatGpcOverride = makeHarness({
    consentRevision: 'rev_hg_o',
    heatmapsAvailable: 'true',
    enableHeatmaps: 'true',
    gpcMode: 'override_all',
    gpcSuppressedPurposes: JSON.stringify(['experience_recording']),
    grantedPurposes: JSON.stringify(['analytics', 'experience_recording'])
  }, { gpc: true, heatmapPage: heatmapNode });
  tabHeatGpcOverride.sent.length = 0;
  tabHeatGpcOverride.win.Signals.updateConsent({ action: 'save', consentRevision: 'rev_hg_o2', purposes: ['analytics', 'experience_recording'] });
  for (const fn of (tabHeatGpcOverride.docListeners.click || [])) {
    fn({ target: new tabHeatGpcOverride.FakeElement(), isTrusted: true, button: 0, clientX: 100, clientY: 100 });
  }
  tabHeatGpcOverride.win.dispatchEvent(new tabHeatGpcOverride.win.Event('pagehide'));
  await Promise.resolve();
  const gpcOverrideHeatEvents = tabHeatGpcOverride.sent.flatMap(r => r.body.events);
  assert.equal(gpcOverrideHeatEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.point').length, 0);
  assert.equal(gpcOverrideHeatEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.reach').length, 0);
  assert.equal(gpcOverrideHeatEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap_click').length, 0);

  let geoPrompts = 0;
  const disabledChannels = [];
  const tabDisabled = makeHarness({
    consentRevision: 'rev_dis',
    heatmapsAvailable: 'false',
    geolocationAvailable: 'false',
    identifyAvailable: 'false'
  }, {
    channels: disabledChannels,
    heatmapPage: heatmapNode,
    onGeolocationPrompt() { geoPrompts++; }
  });
  tabDisabled.sent.length = 0;
  tabDisabled.win.Signals.updateConsent({
    action: 'save',
    consentRevision: 'rev_dis2',
    purposes: ['analytics', 'experience_recording', 'precise_location', 'identity_linkage'],
    externalId: 'user-123'
  });
  for (const fn of (tabDisabled.docListeners.click || [])) {
    fn({ target: new tabDisabled.FakeElement(), isTrusted: true, button: 0, clientX: 100, clientY: 100 });
  }
  tabDisabled.win.dispatchEvent(new tabDisabled.win.Event('pagehide'));
  await Promise.resolve();
  assert.equal(geoPrompts, 0);
  const disabledEvents = tabDisabled.sent.flatMap(r => r.body.events);
  assert.equal(disabledEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.point').length, 0);
  assert.equal(disabledEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.reach').length, 0);
  assert.equal(disabledEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap_click').length, 0);
  assert.equal(disabledEvents.some(ev => ev.external_id !== null), false);

  const tabDisabledSync = makeHarness({
    consentRevision: 'rev_dis_sync',
    heatmapsAvailable: 'false',
    geolocationAvailable: 'false'
  }, {
    heatmapPage: heatmapNode,
    onGeolocationPrompt() { geoPrompts++; }
  });
  tabDisabledSync.sent.length = 0;
  const syncGrant = JSON.stringify({
    type: 'signals:consent-updated',
    action: 'save',
    consentRevision: 'rev_dis_sync2',
    purposes: ['analytics', 'experience_recording', 'precise_location'],
    timestamp: 99
  });
  for (const fn of tabDisabledSync.winListeners.storage) {
    fn({ key: 'signals:consent-ping:wk_test', newValue: syncGrant });
  }
  for (const fn of (tabDisabledSync.docListeners.click || [])) {
    fn({ target: new tabDisabledSync.FakeElement(), isTrusted: true, button: 0, clientX: 50, clientY: 50 });
  }
  tabDisabledSync.win.dispatchEvent(new tabDisabledSync.win.Event('pagehide'));
  await Promise.resolve();
  assert.equal(geoPrompts, 0);
  const disabledSyncEvents = tabDisabledSync.sent.flatMap(r => r.body.events);
  assert.equal(disabledSyncEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.point').length, 0);
  assert.equal(disabledSyncEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap.reach').length, 0);
  assert.equal(disabledSyncEvents.filter(ev => ev.event_name === 'custom.engagement.heatmap_click').length, 0);

  const tabRequiredLocal = makeHarness({
    consentRevision: 'rev_req',
    analyticsBaseline: 'false'
  });
  tabRequiredLocal.sent.length = 0;
  assert.equal(tabRequiredLocal.win.Signals.updateConsent({
    action: 'save',
    consentRevision: null,
    purposes: []
  }), true);
  tabRequiredLocal.win.dispatchEvent(new tabRequiredLocal.win.Event('pagehide'));
  await Promise.resolve();
  assert.ok(tabRequiredLocal.dispatched.includes('signals:consent-withdrawn'));
  assert.equal(tabRequiredLocal.sent.length, 0);
  assert.equal(tabRequiredLocal.win.Signals.track('custom.after_empty_save', {}), false);

  const tabRequiredSync = makeHarness({
    consentRevision: 'rev_req_sync',
    analyticsBaseline: 'false'
  });
  tabRequiredSync.sent.length = 0;
  const emptySavePing = JSON.stringify({
    type: 'signals:consent-updated',
    action: 'save',
    consentRevision: null,
    purposes: [],
    timestamp: 101
  });
  for (const fn of tabRequiredSync.winListeners.storage) {
    fn({ key: 'signals:consent-ping:wk_test', newValue: emptySavePing });
  }
  tabRequiredSync.win.dispatchEvent(new tabRequiredSync.win.Event('pagehide'));
  await Promise.resolve();
  assert.ok(tabRequiredSync.dispatched.includes('signals:consent-withdrawn'));
  assert.equal(tabRequiredSync.sent.length, 0);
  assert.equal(tabRequiredSync.win.Signals.track('custom.after_sync_empty_save', {}), false);

  console.log('JS_OK');
})().catch((err) => {
  console.error(err);
  process.exit(1);
});
JS;

    $process = new Process(['node', '-e', $js], env: ['SIGNALS_BUNDLE' => $bundle]);
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput() . $process->getOutput())
        ->and(mb_trim($process->getOutput()))->toBe('JS_OK');
});
