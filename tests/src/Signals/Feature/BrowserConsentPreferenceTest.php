<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\BrowserConsentTestCase;
use AIArmada\Signals\Features\Ingestion\Api\BrowserConsentCookie;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;

uses(BrowserConsentTestCase::class);

it('requires a deliberate first-party consent choice and stops browser batches after withdrawal', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'Consent preferences', 'slug' => 'consent-preferences']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    $cookieName = BrowserConsentCookie::nameFor($property->id);
    $this->app['router']->middleware('web')->get('/consent-test-page', static fn () => response(Blade::render('<html><body>@signalsTracker</body></html>')));

    $this->get('/signals/privacy')->assertOk()->assertSee('not allowed')->assertCookieMissing($cookieName);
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

    $this->post('/signals/privacy', ['decision' => 'deny'])->assertRedirect(route('signals.consent.show'));
    expect(SignalConsent::query()->count())->toBe(0);

    $response = $this->post('/signals/privacy', ['decision' => 'allow'])->assertRedirect(route('signals.consent.show'))->assertCookie($cookieName);
    $cookie = $response->getCookie($cookieName);
    expect($cookie)->not->toBeNull();
    $value = $cookie->getValue();
    $grant = SignalConsent::query()->sole();
    expect($grant->purposes)->toBe(['analytics']);
    $this->withCookie($cookieName, $value)->get('/signals/privacy')->assertOk()->assertSee('currently allowed');
    $page = $this->withCookie($cookieName, $value)->get('/consent-test-page')->assertOk()->assertSee('data-signals-tracker', false);
    expect($page->getContent())->not->toContain($value);
    $event = ['event_name' => 'custom.consent_preference', 'idempotency_key' => 'consent-preference-1', 'consent_revision' => $grant->revision()];
    $this->withCredentials()->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$event]])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    $this->post('/signals/privacy', ['decision' => 'deny'])->assertRedirect(route('signals.consent.show'))->assertCookieExpired($cookieName);
    expect($grant->fresh()->status)->toBe('withdrawn')
        ->and(SignalInbox::query()->sole()->status)->toBe('discarded');
    $this->withCredentials()->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [[...$event, 'idempotency_key' => 'consent-preference-2']]])->assertAccepted()->assertJsonPath('receipts.0.code', 'consent_denied');
    $this->get('/consent-test-page')->assertOk()->assertDontSee('data-signals-tracker', false);
});

it('keeps consent preferences and withdrawal isolated between properties on the same host', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $first = TrackedProperty::query()->create(['name' => 'First property', 'slug' => 'first-property']);
    $second = TrackedProperty::query()->create(['name' => 'Second property', 'slug' => 'second-property']);
    $firstName = BrowserConsentCookie::nameFor($first->id);
    $secondName = BrowserConsentCookie::nameFor($second->id);
    config()->set('signals.integrations.browser.tracked_property.slug', $first->slug);
    $response = $this->post('/signals/privacy', ['decision' => 'allow'])->assertCookie($firstName);
    $firstCookie = $response->getCookie($firstName);
    expect($firstCookie)->not->toBeNull();
    $this->withCookie($firstName, $firstCookie->getValue());

    config()->set('signals.integrations.browser.tracked_property.slug', $second->slug);
    $this->get('/signals/privacy')->assertOk()->assertSee('not allowed');
    $response = $this->post('/signals/privacy', ['decision' => 'allow'])->assertCookie($secondName)->assertCookieMissing($firstName);
    $secondCookie = $response->getCookie($secondName);
    expect($secondCookie)->not->toBeNull();
    $this->withCookie($secondName, $secondCookie->getValue());
    $this->post('/signals/privacy', ['decision' => 'deny'])->assertCookieExpired($secondName)->assertCookieMissing($firstName);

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
    $response = $this->post('/signals/privacy', ['decision' => 'allow'])->assertRedirect(route('signals.consent.show'))->assertCookie($cookieName);
    $cookie = $response->getCookie($cookieName);
    expect($cookie)->not->toBeNull();
    $this->withCookie($cookieName, $cookie->getValue())->get('/global-consent-test-page')->assertOk()->assertSee('data-signals-tracker', false);
    $this->post('/signals/privacy', ['decision' => 'deny'])->assertRedirect(route('signals.consent.show'))->assertCookieExpired($cookieName);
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
        $this->post('/signals/privacy', ['decision' => 'allow'])->assertNotFound();
        expect(SignalConsent::query()->count())->toBe(0);
    }

    config()->set('signals.integrations.browser.tracked_property.id', $property->id);
    $this->post('/signals/privacy', ['decision' => 'allow'])->assertCookie(BrowserConsentCookie::nameFor($property->id));
    expect(SignalConsent::query()->sole()->tracked_property_id)->toBe($property->id);
});
