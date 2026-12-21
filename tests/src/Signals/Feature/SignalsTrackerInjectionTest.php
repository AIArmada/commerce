<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

it('renders the explicit signals tracker directive into html responses', function (): void {
    config()->set('signals.integrations.browser.auto_inject', false);

    $owner = User::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Signals Browser Property',
        'slug' => 'signals-browser-property',
        'write_key' => 'browser-write-key-0000000000000000000000',
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
    $property->assignOwner($owner)->save();
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);

    $path = '/signals-explicit-' . Str::lower(Str::random(8));

    $this->app['router']->middleware('web')->get($path, static function () {
        return response(Blade::render('<!doctype html><html><body>@signalsTracker</body></html>'));
    });

    $response = $this->get($path);

    $response->assertOk()
        ->assertSee('/api/signals/tracker.js', false)
        ->assertSee('data-write-key="browser-write-key-0000000000000000000000"', false)
        ->assertSee('data-anonymous-id="sigv_', false)
        ->assertSee('data-session-id="sigs_', false);
});

it('escapes tracker attribute values', function (): void {
    config()->set('signals.integrations.browser.auto_inject', false);

    $owner = User::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Signals Escaped Attribute Property',
        'slug' => 'signals-escaped-attribute-property',
        'write_key' => 'browser-key" onerror="alert(1)',
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
    $property->assignOwner($owner)->save();
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);

    $path = '/signals-escaped-attribute-' . Str::lower(Str::random(8));

    $this->app['router']->middleware('web')->get($path, static function () {
        return response(Blade::render('<!doctype html><html><body>@signalsTracker</body></html>'));
    });

    $content = $this->get($path)->getContent();

    expect($content)
        ->toContain('data-write-key="browser-key&quot; onerror=&quot;alert(1)"')
        ->not->toContain('data-write-key="browser-key" onerror="alert(1)"');
});

it('uses the authenticated identifier without exposing email when auth tracking is enabled', function (): void {
    config()->set('signals.integrations.browser.auto_inject', false);
    config()->set('signals.features.auth_tracking.enabled', true);
    config()->set('signals.integrations.browser.identify.enabled', true);

    $owner = User::query()->firstOrFail();
    $this->actingAs($owner);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Signals Auth Tracking Property',
        'slug' => 'signals-auth-tracking-property',
        'write_key' => 'auth-tracking-write-key-000000000000000',
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
    $property->assignOwner($owner)->save();
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);

    $path = '/signals-auth-tracking-' . Str::lower(Str::random(8));

    $this->app['router']->middleware('web')->get($path, static function () {
        return response(Blade::render('<!doctype html><html><body>@signalsTracker</body></html>'));
    });

    $response = $this->get($path);

    $response->assertOk()
        ->assertSee('data-external-id="' . $owner->getAuthIdentifier() . '"', false)
        ->assertDontSee('data-email=', false);
});

it('auto injects the tracker into eligible html responses', function (): void {
    config()->set('signals.integrations.browser.auto_inject', true);

    $owner = User::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Signals Auto Inject Property',
        'slug' => 'signals-auto-inject-property',
        'write_key' => 'auto-inject-write-key-0000000000000000',
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
    $property->assignOwner($owner)->save();
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);

    $path = '/signals-auto-inject-' . Str::lower(Str::random(8));

    $this->app['router']->middleware('web')->get($path, static function () {
        return response('<!doctype html><html><body>Signals auto inject</body></html>');
    });

    $response = $this->get($path);

    $response->assertOk()
        ->assertSee('/api/signals/tracker.js', false)
        ->assertSee('data-write-key="auto-inject-write-key-0000000000000000"', false);
});

it('does not duplicate the tracker when explicit rendering and auto injection are both enabled', function (): void {
    config()->set('signals.integrations.browser.auto_inject', true);

    $owner = User::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Signals Dedupe Property',
        'slug' => 'signals-dedupe-property',
        'write_key' => 'dedupe-write-key-0000000000000000000000',
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
    $property->assignOwner($owner)->save();
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);

    $path = '/signals-dedupe-' . Str::lower(Str::random(8));

    $this->app['router']->middleware('web')->get($path, static function () {
        return response(Blade::render('<!doctype html><html><body>@signalsTracker</body></html>'));
    });

    $content = $this->get($path)->getContent();

    expect(mb_substr_count($content, 'data-signals-tracker="1"'))->toBe(1)
        ->and(mb_substr_count($content, '/api/signals/tracker.js'))->toBe(1);
});

it('suppresses tracker injection for excluded paths and routes', function (): void {
    config()->set('signals.integrations.browser.auto_inject', true);
    config()->set('signals.integrations.browser.exclude_paths', ['admin/*']);
    config()->set('signals.integrations.browser.exclude_routes', ['backoffice.*']);

    $owner = User::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Signals Excluded Property',
        'slug' => 'signals-excluded-property',
        'write_key' => 'excluded-write-key-00000000000000000',
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
    $property->assignOwner($owner)->save();
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);

    $this->app['router']->middleware('web')->get('/admin/dashboard', static function () {
        return response(Blade::render('<!doctype html><html><body>Admin @signalsTracker</body></html>'));
    });
    $this->app['router']->middleware('web')->get('/internal-panel', static function () {
        return response(Blade::render('<!doctype html><html><body>Backoffice @signalsTracker</body></html>'));
    })->name('backoffice.home');
    $this->app['router']->middleware('web')->get('/storefront-page', static function () {
        return response('<!doctype html><html><body>Storefront</body></html>');
    })->name('storefront.home');

    $this->get('/admin/dashboard')->assertOk()->assertDontSee('/api/signals/tracker.js', false);
    $this->get('/internal-panel')->assertOk()->assertDontSee('/api/signals/tracker.js', false);
    $this->get('/storefront-page')->assertOk()->assertSee('/api/signals/tracker.js', false);
});
