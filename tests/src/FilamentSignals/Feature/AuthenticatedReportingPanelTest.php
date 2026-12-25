<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsPanelTestCase;
use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsPanelUser;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DataHealth;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\EventExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Heatmaps;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportOperations;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\SignalsDashboard;
use AIArmada\FilamentSignals\Http\Middleware\ConfigureFilamentSignalsRequest;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

uses(FilamentSignalsPanelTestCase::class);

it('renders the authenticated reporting panel and guided data rather than only invoking page methods', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define('tracked-property.viewAny', static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    Gate::define(SignalPermission::ReportSchedule, static fn (): bool => true);
    config()->set('signals.http.exports_enabled', false);
    config()->set('filament-signals.features.report_operations', true);
    $property = TrackedProperty::query()->create(['name' => 'Panel property', 'slug' => 'panel-property']);
    $date = CarbonImmutable::now()->toDateString();

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'occurred_at' => CarbonImmutable::now(),
        'path' => '/decision-evidence',
    ]);

    $this->get(SignalsDashboard::getUrl())->assertOk()
        ->assertSee('Signals Dashboard')->assertSee('Tracked property')->assertSee('Investigate conversion');

    $this->get(EventExplorer::getUrl([
        'preset' => 'content',
        'trackedPropertyId' => $property->id,
        'dateFrom' => $date,
        'dateTo' => $date,
    ]))->assertOk()->assertSee('Recorded page-view events by normalized path.')->assertSee('/decision-evidence');

    Livewire::test(EventExplorer::class, [
        'trackedPropertyId' => $property->id,
        'dateFrom' => $date,
        'dateTo' => $date,
    ])->set('preset', 'content')->assertSee('/decision-evidence')
        ->callAction('exportCsv')->assertFileDownloaded('signals-explorer.csv')
        ->callAction('exportJson')->assertFileDownloaded('signals-explorer.json');

    $this->get(DataHealth::getUrl(['trackedPropertyId' => $property->id]))->assertOk()
        ->assertSee('Panel property')
        ->assertSee('Pending projection work')
        ->assertSee('Freshness timestamps')
        ->assertSee('Privacy posture')
        ->assertSee('Per-purpose policies')
        ->assertSee('IPv4 /24')
        ->assertSee('IPv6 /48')
        ->assertSee('Min 5 actors')
        ->assertSee('Global Privacy Control (GPC)')
        ->assertSee('Do Not Track (DNT)');

    $this->get(ReportOperations::getUrl())->assertOk()
        ->assertSee('Report Exports and Schedules')->assertSee('Schedule saved report');

    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]]);
    $this->get(Heatmaps::getUrl([
        'trackedPropertyId' => $property->id,
        'path' => '/',
        'pageVersion' => 'home-v1',
        'viewport' => 'desktop',
        'dateFrom' => $date,
        'dateTo' => $date,
        'mapType' => 'click',
    ]))->assertOk()->assertSee('Visual Heatmaps');

    $this->getJson('/api/signals/analytics/exports')->assertNotFound();

    Gate::define(SignalPermission::ReportView, static fn (): bool => false);
    $this->get(EventExplorer::getUrl())->assertForbidden();
    $this->get(DataHealth::getUrl())->assertForbidden();
    $this->get(ReportOperations::getUrl())->assertForbidden();
    $this->get(Heatmaps::getUrl())->assertForbidden();
});

it('suppresses browser tracker on filament panel routes while keeping storefront injection active', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    config()->set('signals.integrations.browser.enabled', true);
    config()->set('signals.integrations.browser.auto_inject', true);
    config()->set('filament-signals.features.exclude_panel_from_browser_tracking', true);

    $property = TrackedProperty::query()->create([
        'name' => 'Storefront Tracking',
        'slug' => 'storefront-tracking',
        'write_key' => 'storefront-tracking-key-000000000000',
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
    $property->assignOwner($owner)->save();
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);

    $this->app['router']->middleware('web')->get('/panel-vs-storefront', static function () {
        return response('<!doctype html><html><body>Storefront</body></html>');
    });

    $this->get('/panel-vs-storefront')->assertOk()->assertSee('/api/signals/tracker.js', false);
    $this->get(SignalsDashboard::getUrl())->assertOk()->assertDontSee('/api/signals/tracker.js', false);
});

it('supports single-tenant panel and livewire widget updates without host middleware while keeping multi-tenant fail closed', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define('tracked-property.viewAny', static fn (): bool => true);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    config()->set('commerce-support.owner.enabled', false);
    config()->set('signals.owner.enabled', false);
    $dashboard = $this->get(SignalsDashboard::getUrl())->assertOk()->assertSee('Signals Dashboard');

    expect(Livewire::getPersistentMiddleware())->toContain(ConfigureFilamentSignalsRequest::class);

    preg_match_all('/wire:snapshot="([^"]+)"/', (string) $dashboard->getContent(), $matches);
    $statsSnapshot = collect($matches[1])
        ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5))
        ->first(static fn (string $json): bool => str_contains($json, 'signals-stats-widget'));

    expect($statsSnapshot)->not->toBeNull();

    $matched = preg_match('/__lazyLoad\(\s*&#039;([^&]+)&#039;\s*\)|__lazyLoad\(\s*\'([^\']+)\'\s*\)/', (string) $dashboard->getContent(), $lazyMatches);
    $lazyParam = $matched === 1 ? ($lazyMatches[1] !== '' ? $lazyMatches[1] : $lazyMatches[2]) : null;
    expect($lazyParam)->not->toBeNull();

    $this->withHeaders(['X-Livewire' => 'true'])
        ->postJson(url(app(HandleRequests::class)->getUpdateUri()), [
            '_token' => csrf_token(),
            'components' => [[
                'snapshot' => $statsSnapshot,
                'updates' => [],
                'calls' => [['path' => '', 'method' => '__lazyLoad', 'params' => [html_entity_decode((string) $lazyParam, ENT_QUOTES | ENT_HTML5)]]],
            ]],
        ])
        ->assertOk()
        ->assertSee('Performance overview');
});

it('keeps multi-tenant reporting panel fail closed without a resolved owner', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define('tracked-property.viewAny', static fn (): bool => true);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
    config()->set('signals.owner.enabled', true);

    $dashboard = $this->get(SignalsDashboard::getUrl())->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', (string) $dashboard->getContent(), $matches);
    $statsSnapshot = collect($matches[1])
        ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5))
        ->first(static fn (string $json): bool => str_contains($json, 'signals-stats-widget'));
    $matched = preg_match('/__lazyLoad\(\s*&#039;([^&]+)&#039;\s*\)|__lazyLoad\(\s*\'([^\']+)\'\s*\)/', (string) $dashboard->getContent(), $lazyMatches);
    $lazyParam = $matched === 1 ? ($lazyMatches[1] !== '' ? $lazyMatches[1] : $lazyMatches[2]) : null;

    expect($statsSnapshot)->not->toBeNull()
        ->and($lazyParam)->not->toBeNull();

    $this->withoutExceptionHandling();
    expect(fn () => $this->withHeaders(['X-Livewire' => 'true'])
        ->postJson(url(app(HandleRequests::class)->getUpdateUri()), [
            '_token' => csrf_token(),
            'components' => [[
                'snapshot' => $statsSnapshot,
                'updates' => [],
                'calls' => [['path' => '', 'method' => '__lazyLoad', 'params' => [html_entity_decode((string) $lazyParam, ENT_QUOTES | ENT_HTML5)]]],
            ]],
        ]))->toThrow(NoCurrentOwnerException::class);
});

it('keeps hybrid panels fail closed when global commerce-support owner scoping is enabled', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define('tracked-property.viewAny', static fn (): bool => true);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
    config()->set('commerce-support.owner.enabled', true);
    config()->set('signals.owner.enabled', false);

    $dashboard = $this->get(SignalsDashboard::getUrl())->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', (string) $dashboard->getContent(), $matches);
    $statsSnapshot = collect($matches[1])
        ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5))
        ->first(static fn (string $json): bool => str_contains($json, 'signals-stats-widget'));
    $matched = preg_match('/__lazyLoad\(\s*&#039;([^&]+)&#039;\s*\)|__lazyLoad\(\s*\'([^\']+)\'\s*\)/', (string) $dashboard->getContent(), $lazyMatches);
    $lazyParam = $matched === 1 ? ($lazyMatches[1] !== '' ? $lazyMatches[1] : $lazyMatches[2]) : null;

    expect($statsSnapshot)->not->toBeNull()
        ->and($lazyParam)->not->toBeNull();

    $this->withoutExceptionHandling();
    expect(fn () => $this->withHeaders(['X-Livewire' => 'true'])
        ->postJson(url(app(HandleRequests::class)->getUpdateUri()), [
            '_token' => csrf_token(),
            'components' => [[
                'snapshot' => $statsSnapshot,
                'updates' => [],
                'calls' => [['path' => '', 'method' => '__lazyLoad', 'params' => [html_entity_decode((string) $lazyParam, ENT_QUOTES | ENT_HTML5)]]],
            ]],
        ]))->toThrow(NoCurrentOwnerException::class);
});

it('renders relaxed privacy notices, warnings, and fail-closed errors on data health', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);

    config()->set('signals.features.privacy.policy_version', '2026-12');
    config()->set('signals.features.privacy.purposes.analytics', 'exempt');
    config()->set('signals.features.ip_tracking.mode', 'raw');
    config()->set('signals.integrations.browser.identifiers.strategy', 'ephemeral_hash');
    config()->set('signals.reporting.privacy.min_cohort_size', 0);
    config()->set('signals.reporting.privacy.suppression_scope', 'all_breakdowns');

    $this->get(DataHealth::getUrl())->assertOk()
        ->assertSee('Privacy posture')
        ->assertSee('2026-12')
        ->assertSee('ephemeral hash')
        ->assertSee('Stored without truncation or hashing')
        ->assertSee('Disabled')
        ->assertSee('Scope: all breakdowns')
        ->assertSee('Relaxed privacy mode is active')
        ->assertSee('Raw IP tracking mode is enabled')
        ->assertSee('Cohort k-anonymity suppression is disabled')
        ->assertSee('Purpose [analytics] is explicitly configured as exempt from consent.');

    config()->set('signals.features.ip_tracking.mode', 'invalid_mode');
    config()->set('signals.integrations.browser.identifiers.strategy', 'invalid_strategy');

    $this->get(DataHealth::getUrl())->assertOk()
        ->assertSee('Configuration errors (fail-closed behavior active)')
        ->assertSee('Invalid signals.features.ip_tracking.mode; failing closed to drop.')
        ->assertSee('Invalid signals.integrations.browser.identifiers.strategy; failing closed to stateless.');
});
