<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Browser\EntryPoints\Http\Middleware\BootstrapSignalsBrowserContext;
use AIArmada\Signals\Features\Browser\Queries\SignalsTrackerRenderer;
use AIArmada\Signals\Features\Browser\Support\TrackerBundleCache;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Api\BrowserIdentifierStrategy;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPostureRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\Http\EphemeralIdentifierGenerator;
use AIArmada\Signals\Support\Http\SignalsBrowserContextManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

uses(SignalsTestCase::class);

function idStrategyProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'ID Strategy ' . $slug,
        'slug' => $slug,
        'write_key' => 'wk-' . $slug,
    ]);
}

it('sets cookie identifiers under cookie strategy and warns under anonymous analytics', function (): void {
    $property = idStrategyProperty('commerce-browser');
    config()->set('signals.integrations.browser.enabled', true);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    config()->set('signals.integrations.browser.identifiers.strategy', BrowserIdentifierStrategy::Cookie->value);

    $request = Request::create('/shop', 'GET');
    app()->instance('request', $request);

    $response = app(BootstrapSignalsBrowserContext::class)->handle($request, static fn () => response('<html><body></body></html>'));

    $cookieNames = array_map(static fn ($cookie): string => $cookie->getName(), $response->headers->getCookies());
    expect($cookieNames)->toContain('sig_vid', 'sig_sid');

    $posture = app(PrivacyPostureRead::class)->current($property->id);
    expect($posture->identifierStrategy)->toBe('cookie')
        ->and(implode(' ', $posture->warnings))->toContain('Cookie identifiers');
});

it('derives stable rotating ephemeral hashes without setting cookies and clears stale ones', function (): void {
    $property = idStrategyProperty('commerce-browser');
    config()->set('signals.integrations.browser.enabled', true);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    config()->set('signals.integrations.browser.identifiers.strategy', BrowserIdentifierStrategy::EphemeralHash->value);
    config()->set('signals.integrations.browser.identifiers.ephemeral_rotation_hours', 24);
    Cache::flush();

    $request = Request::create('/shop', 'GET', server: [
        'REMOTE_ADDR' => '203.0.113.10',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 TestAgent',
    ]);
    $request->cookies->set('sig_vid', 'stale-visitor');
    $request->cookies->set('sig_sid', 'stale-session');
    app()->instance('request', $request);

    $manager = app(SignalsBrowserContextManager::class);
    $response = app(BootstrapSignalsBrowserContext::class)->handle($request, static fn () => response('ok'));
    $first = $manager->current($request);

    expect($first)->not->toBeNull()
        ->and($first->strategy)->toBe(BrowserIdentifierStrategy::EphemeralHash)
        ->and($first->visitorId)->toStartWith('sige_')
        ->and($first->sessionId)->toStartWith('siges_');

    $cleared = array_filter($response->headers->getCookies(), static fn ($cookie): bool => in_array($cookie->getName(), ['sig_vid', 'sig_sid'], true));
    foreach ($cleared as $cookie) {
        expect($cookie->getValue())->toBeNull();
    }

    $generator = app(EphemeralIdentifierGenerator::class);
    $second = $generator->derive($property->id, '203.0.113.10', 'Mozilla/5.0 TestAgent');
    expect($second['visitor_id'])->toBe($first->visitorId)
        ->and($second['session_id'])->toBe($first->sessionId);

    $otherProperty = $generator->derive('other-property', '203.0.113.10', 'Mozilla/5.0 TestAgent');
    expect($otherProperty['visitor_id'])->not->toBe($first->visitorId);

    $this->travel(25)->hours();
    $rotated = $generator->derive($property->id, '203.0.113.10', 'Mozilla/5.0 TestAgent');
    expect($rotated['visitor_id'])->not->toBe($first->visitorId)
        ->and($rotated['session_id'])->not->toBe($first->sessionId);

    $markup = app(SignalsTrackerRenderer::class)->render();
    expect($markup)->toContain('data-identifier-strategy="ephemeral_hash"')
        ->and($markup)->toContain('data-anonymous-id="sige_')
        ->and($markup)->toContain('data-session-id="siges_');
});

it('omits cookies and identifiers under stateless strategy while accepting null identity events', function (): void {
    $property = idStrategyProperty('commerce-browser');
    config()->set('signals.integrations.browser.enabled', true);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    config()->set('signals.integrations.browser.identifiers.strategy', BrowserIdentifierStrategy::Stateless->value);

    $request = Request::create('/shop', 'GET');
    app()->instance('request', $request);

    $response = app(BootstrapSignalsBrowserContext::class)->handle($request, static fn () => response('ok'));
    $context = app(SignalsBrowserContextManager::class)->current($request);

    expect($context)->not->toBeNull()
        ->and($context->strategy)->toBe(BrowserIdentifierStrategy::Stateless)
        ->and($context->visitorId)->toBeNull()
        ->and($context->sessionId)->toBeNull()
        ->and($response->headers->getCookies())->toBeEmpty();

    $markup = app(SignalsTrackerRenderer::class)->render();
    expect($markup)->toContain('data-identifier-strategy="stateless"')
        ->and($markup)->not->toContain('data-anonymous-id=')
        ->and($markup)->not->toContain('data-session-id=');

    $event = app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'session_identifier' => 'sigm_stateless_page_1',
    ], trusted: false);

    expect($event)->toBeInstanceOf(SignalEvent::class)
        ->and($event->signal_identity_id)->toBeNull()
        ->and($event->signal_session_id)->not->toBeNull()
        ->and(SignalSession::query()->find($event->signal_session_id)?->signal_identity_id)->toBeNull();
});

it('fails closed to stateless when an invalid identifier strategy is configured', function (): void {
    config()->set('signals.integrations.browser.identifiers.strategy', 'bogus');

    expect(app(SignalsBrowserContextManager::class)->strategy())->toBe(BrowserIdentifierStrategy::Stateless)
        ->and(app(PrivacyPostureRead::class)->current()->errors)->not->toBeEmpty();
});

it('fails closed to null ephemeral identifiers when cache is unavailable', function (): void {
    config()->set('signals.integrations.browser.identifiers.strategy', BrowserIdentifierStrategy::EphemeralHash->value);
    Cache::shouldReceive('get')->andThrow(new RuntimeException('Cache down'));

    $derived = app(EphemeralIdentifierGenerator::class)->derive('prop-1', '203.0.113.10', 'Mozilla/5.0');

    expect($derived['visitor_id'])->toBeNull()
        ->and($derived['session_id'])->toBeNull();
});

it('keeps tracker-manifest.php hashes synchronized with asset files', function (): void {
    $directory = dirname(__DIR__, 4) . '/packages/signals/resources/js';
    $manifest = require $directory . '/tracker-manifest.php';
    $computed = TrackerBundleCache::computeManifest($directory);

    expect($manifest)->toBe($computed);
});
