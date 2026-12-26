<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsPanelTestCase;
use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsPanelUser;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource\Pages\CreateSignalGoal;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource\Pages\EditSignalGoal;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ConversionFunnelReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\CustomDashboards;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DataHealth;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\EventExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\GoalsReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Heatmaps;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\LiveActivityReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportOperations;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportPage;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\SignalsDashboard;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Pages\CreateSavedSignalReport;
use AIArmada\FilamentSignals\Http\Middleware\ConfigureFilamentSignalsRequest;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\DashboardLayoutAdministration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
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
        ->assertSee('Signals Dashboard')->assertSee('Tracked property')->assertSee('Date preset')->assertSee('Investigate conversion');

    $this->get(LiveActivityReport::getUrl(['trackedPropertyId' => $property->id]))->assertOk()
        ->assertSee('Live visitors right now')
        ->assertSee('Active visitors')
        ->assertSee('Current pages')
        ->assertSee('Active movement (entry → current)')
        ->assertSee('Today')
        ->assertSee('This week')
        ->assertSee('Last month');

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
        ->assertSee('Report Exports and Schedules')->assertSee('Schedule saved report')
        ->assertSee('Export saved report');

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

it('hides creation paths without goal or saved-report permission', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    $property = TrackedProperty::query()->create(['name' => 'Shop', 'slug' => 'shop']);
    $scope = ['trackedPropertyId' => $property->id, 'dateFrom' => '2026-08-01', 'dateTo' => '2026-08-07'];

    $this->get(GoalsReport::getUrl($scope))->assertOk()
        ->assertSee('Goal performance')->assertSee('Shop · All visitors · Aug 1, 2026')
        ->assertDontSee('Signals workspace')->assertDontSee('Browse reports and tools')
        ->assertDontSee('New goal')->assertDontSee('New funnel')->assertDontSee('Manage goals');
});

it('exposes permitted creation paths from the goals and funnel reports', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define('signal-goal.viewAny', static fn (): bool => true);
    Gate::define('signal-goal.create', static fn (): bool => true);
    Gate::define('saved-signal-report.create', static fn (): bool => true);
    Gate::define('saved-signal-report.viewAny', static fn (): bool => true);
    $property = TrackedProperty::query()->create(['name' => 'Shop', 'slug' => 'shop']);
    $scope = ['trackedPropertyId' => $property->id, 'dateFrom' => '2026-08-01', 'dateTo' => '2026-08-07'];

    $this->get(GoalsReport::getUrl($scope))->assertOk()
        ->assertSee('New goal')
        ->assertSee(SignalGoalResource::getUrl('create', ['property' => $property->id]));

    $this->get(ConversionFunnelReport::getUrl($scope))->assertOk()
        ->assertSee('New funnel')
        ->assertSee(SavedSignalReportResource::getUrl('create', ['type' => 'conversion_funnel', 'property' => $property->id]));

    $conversionChildren = collect(Filament::getPanel('signals-test')->getNavigation())
        ->first(static fn (NavigationGroup $group): bool => (string) $group->getLabel() === 'Insights')
        ?->getItems() ?? [];
    $manageGoalsParent = collect($conversionChildren)
        ->first(static fn ($item): bool => (string) $item->getLabel() === 'Conversion');

    expect($manageGoalsParent)->not->toBeNull();
    expect(collect($manageGoalsParent->getChildItems())->map(static fn ($item): string => (string) $item->getLabel()))->toContain('Manage goals');

    $this->get(SignalGoalResource::getUrl('create', ['property' => $property->id]))->assertOk()->assertSee('Shop');

    Livewire::withQueryParams(['property' => $property->id])
        ->test(CreateSignalGoal::class)
        ->fillForm(['name' => 'Purchase', 'slug' => 'purchase', 'event_name' => 'conversion.completed'])
        ->call('create')->assertHasNoFormErrors();

    $goal = SignalGoal::query()->forOwner()->where('slug', 'purchase')->sole();
    expect($goal->tracked_property_id)->toBe($property->id)
        ->and($goal->conditions)->toBeEmpty();
});

it('builds an active funnel from the shortcut and opens it with its saved definition', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define('saved-signal-report.create', static fn (): bool => true);
    Gate::define('saved-signal-report.viewAny', static fn (): bool => true);
    $property = TrackedProperty::query()->create(['name' => 'Storefront', 'slug' => 'storefront']);

    Livewire::withQueryParams(['type' => 'invalid', 'property' => 'invalid', 'segment' => ['bad']])
        ->test(CreateSavedSignalReport::class)
        ->assertFormSet(['report_type' => null, 'tracked_property_id' => null, 'signal_segment_id' => null]);

    $form = Livewire::withQueryParams(['type' => 'conversion_funnel', 'property' => $property->id])
        ->test(CreateSavedSignalReport::class)
        ->assertSee('Funnel Settings')
        ->assertFormSet(['report_type' => 'conversion_funnel', 'tracked_property_id' => $property->id])
        ->fillForm(['name' => 'Purchase journey', 'slug' => 'purchase-journey'])
        ->call('create')->assertHasNoFormErrors();

    $report = SavedSignalReport::query()->forOwner()->where('slug', 'purchase-journey')->sole();
    $url = ConversionFunnelReport::getUrl(['savedReportId' => $report->id]);
    $form->assertRedirect($url);
    $this->get($url)->assertOk()->assertSee('Purchase journey');
    $this->get(SavedSignalReportResource::getUrl())->assertOk()->assertSee($url);

    $report->is_active = false;
    expect(ReportPage::urlForReport($report))->toBeNull();
    $report->is_active = true;
    config()->set('filament-signals.features.conversion_funnel', false);
    expect(ReportPage::urlForReport($report))->toBeNull();
});

it('requires a goal on goal funnel steps instead of failing on save', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define('saved-signal-report.create', static fn (): bool => true);
    Gate::define('saved-signal-report.viewAny', static fn (): bool => true);
    $property = TrackedProperty::query()->create(['name' => 'Storefront', 'slug' => 'storefront']);

    Livewire::withQueryParams(['type' => 'conversion_funnel', 'property' => $property->id])
        ->test(CreateSavedSignalReport::class)
        ->fillForm([
            'name' => 'Broken funnel',
            'slug' => 'broken-funnel',
            'settings.funnel_steps' => [
                ['label' => 'Start', 'step_type' => 'event', 'event_name' => 'page_view'],
                ['label' => 'Finish', 'step_type' => 'goal'],
            ],
        ])
        ->call('create')
        ->assertHasFormErrors();

    expect(SavedSignalReport::query()->forOwner()->where('slug', 'broken-funnel')->exists())->toBeFalse();
});

it('surfaces invalid goal conditions as form errors instead of failing on save', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define('signal-goal.create', static fn (): bool => true);
    Gate::define('signal-goal.viewAny', static fn (): bool => true);
    $property = TrackedProperty::query()->create(['name' => 'Storefront', 'slug' => 'storefront']);

    Livewire::withQueryParams(['property' => $property->id])
        ->test(CreateSignalGoal::class)
        ->fillForm([
            'name' => 'Broken goal',
            'slug' => 'broken-goal',
            'event_name' => 'purchase.completed',
            'conditions' => [
                ['field' => 'not_a_field', 'operator' => 'equals', 'value' => 'x'],
            ],
        ])
        ->call('create')
        ->assertHasFormErrors();

    expect(SignalGoal::query()->forOwner()->where('slug', 'broken-goal')->exists())->toBeFalse();
});

it('keeps the goal slug stable when the goal is renamed on edit', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define('signal-goal.create', static fn (): bool => true);
    Gate::define('signal-goal.update', static fn (): bool => true);
    Gate::define('signal-goal.viewAny', static fn (): bool => true);
    Gate::define('signal-goal.view', static fn (): bool => true);
    $property = TrackedProperty::query()->create(['name' => 'Storefront', 'slug' => 'storefront']);

    Livewire::withQueryParams(['property' => $property->id])
        ->test(CreateSignalGoal::class)
        ->fillForm(['name' => 'Purchase', 'slug' => 'purchase', 'event_name' => 'purchase.completed'])
        ->call('create')->assertHasNoFormErrors();

    $goal = SignalGoal::query()->forOwner()->where('slug', 'purchase')->sole();

    Livewire::test(EditSignalGoal::class, ['record' => $goal->id])
        ->fillForm(['name' => 'Purchase Renamed'])
        ->call('save')->assertHasNoFormErrors();

    expect($goal->refresh()->name)->toBe('Purchase Renamed')
        ->and($goal->slug)->toBe('purchase');
});

it('opens every supported saved report in the matching workspace', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);

    foreach (SavedSignalReportDefinition::reportTypeOptions() as $type => $label) {
        $report = SavedSignalReport::query()->create([
            'name' => "Saved $label",
            'slug' => "saved-$type",
            'report_type' => $type,
            'is_active' => true,
        ]);
        $url = ReportPage::urlForReport($report);
        expect($url)->toBeString();
        $this->get($url)->assertOk()->assertSee("Saved $label")->assertSee('Date presets');
    }

    Gate::define(SignalPermission::ReportView, static fn (): bool => false);
    expect(ReportPage::urlForReport($report))->toBeNull();
});

it('queues and schedules a funnel from the panel and opens the matching dashboard widget', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    foreach ([SignalPermission::ReportView, SignalPermission::ReportExport, SignalPermission::ReportSchedule, SignalPermission::DashboardManage] as $ability) {
        Gate::define($ability, static fn (): bool => true);
    }
    $property = TrackedProperty::query()->create(['name' => 'Shop', 'slug' => 'shop']);
    $report = SavedSignalReport::query()->create([
        'name' => 'Checkout funnel', 'slug' => 'checkout-funnel', 'report_type' => 'conversion_funnel', 'tracked_property_id' => $property->id,
    ]);
    $this->get(ConversionFunnelReport::getUrl(['savedReportId' => $report->id]))->assertOk()->assertSee('Delivery')->assertSee('Schedule saved report');

    Livewire::test(ReportOperations::class)
        ->mountAction('exportReport', ['report' => $report->id, 'from' => '2026-08-01', 'until' => '2026-08-12'])
        ->assertSchemaStateSet(['report_id' => $report->id, 'from' => '2026-08-01', 'until' => '2026-08-12'])
        ->callMountedAction()->assertHasNoActionErrors()
        ->assertNotified('Export queued')
        ->callAction('scheduleReport', ['report_id' => $report->id, 'format' => 'csv', 'cadence' => 'weekly'])
        ->assertHasNoActionErrors()->assertNotified('Report scheduled')->assertSee('Weekly');

    $dashboard = app(DashboardLayoutAdministration::class)->save(null, 'Shop', [
        ['report_id' => $report->id, 'width' => 1, 'compare' => true],
    ]);
    $this->get(CustomDashboards::getUrl(['dashboardId' => $dashboard]))
        ->assertOk()->assertSee('Checkout funnel')->assertSee('Previous period')->assertSee('Reached')
        ->assertSee('/signals/conversion-funnel?');

    Gate::define(SignalPermission::ReportSchedule, static fn (): bool => false);
    Livewire::test(ReportOperations::class)->assertActionHidden('scheduleReport');
});
