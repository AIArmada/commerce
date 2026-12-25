<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Browser\EntryPoints\Http\TrackerScriptController;
use AIArmada\Signals\Features\Browser\EntryPoints\Listeners\InjectSignalsTrackerIntoHtmlResponse;
use AIArmada\Signals\Features\Browser\Support\TrackerBundleCache;
use AIArmada\Signals\Features\Ingestion\Actions\AdministerInteractionRule;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Api\BrowserConsentCookie;
use AIArmada\Signals\Features\Ingestion\Api\BrowserInteractionRules;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\BrowserContextCache;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function wave5BrowserProperty(string $prefix): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Wave5 ' . $prefix,
        'slug' => $prefix . '-' . Str::lower(Str::random(8)),
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
}

/**
 * @return array{0: mixed, 1: int}
 */
function wave5MeasureBrowser(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $result = $callback();
        $queries = count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    return [$result, $queries];
}

function wave5UseRequestConsentResolver(): void
{
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    config()->set('signals.integrations.browser.consent.enabled', true);
    config()->set('signals.integrations.browser.auto_inject', false);
}

function wave5ConsentCookie(TrackedProperty $property, string $subject, string $token): BrowserConsentCookie
{
    return new BrowserConsentCookie($property->id, $subject, $token);
}

it('serves unconsented html without cookies with zero warm database queries', function (): void {
    wave5UseRequestConsentResolver();
    $property = wave5BrowserProperty('wave5-unconsented');
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    $path = '/wave5-unconsented-' . Str::lower(Str::random(8));
    $this->app['router']->middleware('web')->get($path, static function () {
        return response(Blade::render('<!doctype html><html><body>@signalsTracker</body></html>'));
    });

    Cache::flush();
    app()->forgetInstance(BrowserContextCache::class);
    [$firstResponse, $firstQueries] = wave5MeasureBrowser(fn () => $this->get($path));
    $firstResponse->assertOk()->assertDontSee('data-signals-tracker', false);

    app()->forgetInstance(BrowserContextCache::class);
    [$response, $queries] = wave5MeasureBrowser(fn () => $this->get($path));

    $response->assertOk()->assertDontSee('data-signals-tracker', false);
    expect($firstQueries)->toBeLessThanOrEqual(1)
        ->and($queries)->toBe(0);
});

it('serves consented html within the cold and warm database query budgets', function (): void {
    wave5UseRequestConsentResolver();
    $property = wave5BrowserProperty('wave5-consented');
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    $subject = bin2hex(random_bytes(32));
    $token = app(ManageSignalConsent::class)->grant($property->id, $subject, ['analytics'], CarbonImmutable::now()->addDays(30));
    $cookie = wave5ConsentCookie($property, $subject, $token);
    $path = '/wave5-consented-' . Str::lower(Str::random(8));
    $this->app['router']->middleware('web')->get($path, static function () {
        return response(Blade::render('<!doctype html><html><body>@signalsTracker</body></html>'));
    });

    Cache::flush();
    app()->forgetInstance(BrowserContextCache::class);
    $this->withCookie(BrowserConsentCookie::nameFor($property->id), $cookie->value());

    [$coldResponse, $coldQueries] = wave5MeasureBrowser(fn () => $this->get($path));

    $coldResponse->assertOk()
        ->assertSee('data-signals-tracker="1"', false)
        ->assertSee('/api/signals/tracker.js?v=' . TrackerScriptController::version(), false);
    expect($coldResponse->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($coldQueries)->toBeLessThanOrEqual(3);

    app()->forgetInstance(BrowserContextCache::class);
    [$warmResponse, $warmQueries] = wave5MeasureBrowser(fn () => $this->get($path));

    $warmResponse->assertOk()
        ->assertSee('data-signals-tracker="1"', false);
    expect($warmResponse->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($warmQueries)->toBeLessThanOrEqual(2);
});

it('invalidates memoized consent when consent is withdrawn inside the request', function (): void {
    wave5UseRequestConsentResolver();
    $property = wave5BrowserProperty('wave5-withdraw');
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    $subject = bin2hex(random_bytes(32));
    $token = app(ManageSignalConsent::class)->grant($property->id, $subject, ['analytics'], CarbonImmutable::now()->addDays(30));
    $cookie = wave5ConsentCookie($property, $subject, $token);
    $path = '/wave5-withdraw-' . Str::lower(Str::random(8));
    $this->app['router']->middleware('web')->get($path, static function () use ($property, $subject) {
        app(ManageSignalConsent::class)->withdraw($property->id, $subject);

        return response('<!doctype html><html><body>Withdrawn</body></html>');
    });

    $response = $this->withCookie(BrowserConsentCookie::nameFor($property->id), $cookie->value())->get($path);

    $response->assertOk()
        ->assertCookieExpired('sig_vid')
        ->assertCookieExpired('sig_sid');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and(SignalConsent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->sole()->status)->toBe('withdrawn');
});

it('invalidates memoized consent when a subject is erased inside the request', function (): void {
    wave5UseRequestConsentResolver();
    $property = wave5BrowserProperty('wave5-erase');
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    $subject = bin2hex(random_bytes(32));
    $token = app(ManageSignalConsent::class)->grant($property->id, $subject, ['analytics'], CarbonImmutable::now()->addDays(30));
    $cookie = wave5ConsentCookie($property, $subject, $token);
    $path = '/wave5-erase-' . Str::lower(Str::random(8));
    $this->app['router']->middleware('web')->get($path, static function () use ($property, $subject) {
        app(ManageSignalSubject::class)->delete($property->id, $subject);

        return response('<!doctype html><html><body>Erased</body></html>');
    });

    $response = $this->withCookie(BrowserConsentCookie::nameFor($property->id), $cookie->value())->get($path);

    $response->assertOk()
        ->assertCookieExpired('sig_vid')
        ->assertCookieExpired('sig_sid');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
});

it('serves the tracker script with immutable caching, etags and not modified responses', function (): void {
    $version = TrackerScriptController::version();
    $revalidated = $this->get('/api/signals/tracker.js');

    $revalidated->assertOk();
    expect($revalidated->headers->get('Cache-Control'))->toContain('public')
        ->toContain('max-age=3600')
        ->toContain('must-revalidate');

    $response = $this->get('/api/signals/tracker.js?v=' . $version);

    $response->assertOk();
    $etag = $response->headers->get('ETag');

    expect($etag)->toBeString()->toStartWith('"')->toEndWith('"')
        ->and($response->headers->get('Cache-Control'))->toContain('public')
        ->toContain('max-age=86400')
        ->toContain('immutable');

    $conditional = $this->withHeaders(['If-None-Match' => $etag])->get('/api/signals/tracker.js?v=' . $version);

    $conditional->assertStatus(304);
    expect($conditional->getContent())->toBe('')
        ->and($conditional->headers->get('ETag'))->toBe($etag);
});

it('keeps the tracker manifest aligned with live javascript assets', function (): void {
    $directory = dirname(__DIR__, 4) . '/packages/signals/resources/js';
    $manifest = require $directory . '/tracker-manifest.php';
    $expected = TrackerBundleCache::computeManifest($directory);

    expect($manifest)->toBeArray()
        ->and($manifest['files'] ?? null)->toBe($expected['files'])
        ->and($manifest['fingerprint'] ?? null)->toBe($expected['fingerprint']);
});

it('invalidates tracker bundles when same-size same-mtime assets change content', function (): void {
    $directory = sys_get_temp_dir() . '/signals-tracker-' . bin2hex(random_bytes(8));
    $mtime = 1_700_000_000;
    $firstMarker = bin2hex(random_bytes(4));
    $secondMarker = bin2hex(random_bytes(4));
    $files = [
        'tracker.js' => 'const marker = "' . $firstMarker . '";' . "\n",
        'transport.js' => "export function createSignalsTransport() { return {}; }\n",
        'performance.js' => "export function createSignalsPerformance() { return {}; }\n",
        'engagement.js' => "export function createSignalsEngagement() { return {}; }\n",
        'heatmaps.js' => "export function createSignalsHeatmaps() { return {}; }\n",
    ];

    try {
        mkdir($directory, 0777, true);

        foreach ($files as $file => $contents) {
            $path = $directory . '/' . $file;
            file_put_contents($path, $contents);
            touch($path, $mtime);
        }

        $cache = app(TrackerBundleCache::class);
        $cache->flush();
        $first = $cache->resolve($directory);

        $trackerPath = $directory . '/tracker.js';
        $originalSize = filesize($trackerPath);
        file_put_contents($trackerPath, 'const marker = "' . $secondMarker . '";' . "\n");
        touch($trackerPath, $mtime);
        clearstatcache(true, $trackerPath);

        $second = $cache->resolve($directory);

        expect(filesize($trackerPath))->toBe($originalSize)
            ->and(filemtime($trackerPath))->toBe($mtime)
            ->and($second['script'])->not->toBe($first['script'])
            ->and($second['version'])->not->toBe($first['version'])
            ->and($second['etag'])->not->toBe($first['etag']);
    } finally {
        if (is_dir($directory)) {
            foreach (glob($directory . '/*') ?: [] as $path) {
                unlink($path);
            }

            rmdir($directory);
        }
    }
});

it('caches active interaction rules and invalidates them on administration changes', function (): void {
    $property = wave5BrowserProperty('wave5-rules');
    $rules = app(BrowserInteractionRules::class);
    $administration = app(AdministerInteractionRule::class);
    $firstId = $administration->create([
        'tracked_property_id' => $property->id,
        'name' => 'Wave5 First',
        'slug' => 'wave5-first',
        'trigger_type' => 'click',
        'event_name' => 'custom.first',
        'selector' => '.first',
        'sort_order' => 1,
        'is_active' => true,
    ]);
    $secondId = $administration->create([
        'tracked_property_id' => $property->id,
        'name' => 'Wave5 Second',
        'slug' => 'wave5-second',
        'trigger_type' => 'click',
        'event_name' => 'custom.second',
        'selector' => '.second',
        'sort_order' => 2,
        'is_active' => true,
    ]);

    expect($rules->forProperty($property->id))->toHaveCount(2);

    [$cached, $queries] = wave5MeasureBrowser(fn () => $rules->forProperty($property->id));
    expect($cached)->toHaveCount(2)
        ->and($queries)->toBe(0);

    $thirdId = $administration->create([
        'tracked_property_id' => $property->id,
        'name' => 'Wave5 Third',
        'slug' => 'wave5-third',
        'trigger_type' => 'click',
        'event_name' => 'custom.third',
        'selector' => '.third',
        'sort_order' => 3,
        'is_active' => true,
    ]);

    expect($rules->forProperty($property->id))->toHaveCount(3);

    $administration->update($thirdId, ['is_active' => false]);
    expect($rules->forProperty($property->id))->toHaveCount(2);

    $administration->delete($firstId);
    expect($rules->forProperty($property->id))->toHaveCount(1);

    $administration->delete($secondId);
    expect($rules->forProperty($property->id))->toHaveCount(0);
});

it('does not resolve the tracker injection renderer when browser tracking is disabled', function (): void {
    config()->set('signals.integrations.browser.enabled', false);

    Event::dispatch(new RequestHandled(
        Request::create('/wave5-listener', 'POST'),
        response('<!doctype html><html><body>disabled</body></html>', 200, ['Content-Type' => 'text/html']),
    ));

    expect(app()->resolved(InjectSignalsTrackerIntoHtmlResponse::class))->toBeFalse();

    config()->set('signals.integrations.browser.enabled', true);
    config()->set('signals.integrations.browser.auto_inject', true);

    Event::dispatch(new RequestHandled(
        Request::create('/wave5-listener', 'POST'),
        response('<!doctype html><html><body>enabled</body></html>', 200, ['Content-Type' => 'text/html']),
    ));

    expect(app()->resolved(InjectSignalsTrackerIntoHtmlResponse::class))->toBeTrue();
});
