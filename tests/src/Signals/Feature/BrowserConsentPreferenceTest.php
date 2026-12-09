<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\BrowserConsentTestCase;
use AIArmada\Signals\Features\Ingestion\Api\BrowserConsentCookie;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Illuminate\Support\Facades\Blade;

uses(BrowserConsentTestCase::class);

it('requires a deliberate first-party consent choice and stops browser batches after withdrawal', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'Consent preferences', 'slug' => 'consent-preferences']);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    $this->app['router']->middleware('web')->get('/consent-test-page', static fn () => response(Blade::render('<html><body>@signalsTracker</body></html>')));

    $this->get('/signals/privacy')->assertOk()->assertSee('not allowed')->assertCookieMissing(BrowserConsentCookie::NAME);
    $this->get('/consent-test-page')->assertOk()->assertDontSee('data-signals-tracker', false);
    $this->post('/signals/privacy', ['decision' => 'deny'])->assertRedirect(route('signals.consent.show'));
    expect(SignalConsent::query()->count())->toBe(0);

    $response = $this->post('/signals/privacy', ['decision' => 'allow'])->assertRedirect(route('signals.consent.show'))->assertCookie(BrowserConsentCookie::NAME);
    $cookie = $response->getCookie(BrowserConsentCookie::NAME);
    expect($cookie)->not->toBeNull();
    $value = $cookie->getValue();
    $grant = SignalConsent::query()->sole();
    expect($grant->purposes)->toBe(['analytics']);
    $this->withCookie(BrowserConsentCookie::NAME, $value)->get('/signals/privacy')->assertOk()->assertSee('currently allowed');
    $page = $this->withCookie(BrowserConsentCookie::NAME, $value)->get('/consent-test-page')->assertOk()->assertSee('data-signals-tracker', false);
    expect($page->getContent())->not->toContain($value);
    $event = ['event_name' => 'custom.consent_preference', 'idempotency_key' => 'consent-preference-1', 'consent_revision' => $grant->revision()];
    $this->withCredentials()->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$event]])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    $this->post('/signals/privacy', ['decision' => 'deny'])->assertRedirect(route('signals.consent.show'))->assertCookieExpired(BrowserConsentCookie::NAME);
    expect($grant->fresh()->status)->toBe('withdrawn')
        ->and(SignalInbox::query()->sole()->status)->toBe('discarded');
    $this->withCredentials()->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [[...$event, 'idempotency_key' => 'consent-preference-2']]])->assertAccepted()->assertJsonPath('receipts.0.code', 'consent_denied');
    $this->get('/consent-test-page')->assertOk()->assertDontSee('data-signals-tracker', false);
});
