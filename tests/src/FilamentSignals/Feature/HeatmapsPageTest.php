<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsPanelTestCase;
use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsPanelUser;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Heatmaps;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

require_once __DIR__ . '/../Fixtures/heatmap-fixtures.php';

uses(FilamentSignalsPanelTestCase::class);

function heatmapPanelConfigure(string $slug): array
{
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    return [$owner, filamentHeatmapProperty($slug, $owner)];
}

it('renders visual click heatmaps with controls, snapshot image, element breakdown and navigation', function (): void {
    [$owner, $property] = heatmapPanelConfigure('heatmap-panel');
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::HeatmapCapture, static fn (): bool => true);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]]);
    config()->set('filament-signals.features.heatmaps', true);

    $snapshot = filamentHeatmapSnapshot($property);
    $date = CarbonImmutable::now()->toDateString();

    for ($index = 0; $index < 5; $index++) {
        $consent = filamentHeatmapGrant($property, 'viewer-' . $index);
        filamentHeatmapEvent($property, $consent, 'custom.engagement.heatmap.point', filamentHeatmapPoint([
            'element_key' => 'hero-explore-collection',
            'element_x_bp' => 5000,
            'element_y_bp' => 5000,
            'rage' => true,
            'dead' => true,
        ]));
    }

    expect(Heatmaps::getNavigationGroup())->toBe(config('filament-signals.navigation.group'))
        ->and(Heatmaps::getNavigationSort())->toBe(25)
        ->and(Heatmaps::canAccess())->toBeTrue();

    $url = Heatmaps::getUrl([
        'trackedPropertyId' => $property->id,
        'path' => '/',
        'pageVersion' => 'home-v1',
        'viewport' => HeatmapViewport::Desktop->value,
        'dateFrom' => $date,
        'dateTo' => $date,
        'mapType' => 'click',
    ]);

    $this->get($url)->assertOk()
        ->assertSee('Visual Heatmaps')
        ->assertSee('Cohort minimum')
        ->assertSee('distinct eligible subjects')
        ->assertDontSee('distinct consenting subjects')
        ->assertSee('Sampling')
        ->assertSee('Effective resolution')
        ->assertSee('hero-explore-collection')
        ->assertSee('filament-signals/heatmap-snapshots/' . $snapshot->id, false)
        ->assertSee('wire:model.live="mapType"', false)
        ->assertSee('signals-heatmap-overlay', false)
        ->assertDontSee('Viewport click distribution')
        ->assertDontSee('heatmap_cell');

    Livewire::test(Heatmaps::class, [
        'trackedPropertyId' => $property->id,
        'path' => '/',
        'pageVersion' => 'home-v1',
        'viewport' => HeatmapViewport::Desktop->value,
        'dateFrom' => $date,
        'dateTo' => $date,
        'mapType' => 'click',
    ])->assertSee('hero-explore-collection')
        ->assertSee('100.00')
        ->set('mapType', 'rage')
        ->assertSee('hero-explore-collection');

    Gate::define(SignalPermission::ReportView, static fn (): bool => false);
    $this->get($url)->assertForbidden();

    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    config()->set('filament-signals.features.heatmaps', false);
    expect(Heatmaps::canAccess())->toBeFalse();
    $this->get($url)->assertForbidden();
});

it('shows scroll-reach bands with complementary suppression and clear version-mismatch states', function (): void {
    [$owner, $property] = heatmapPanelConfigure('heatmap-scroll-panel');
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]]);
    config()->set('filament-signals.features.heatmaps', true);

    $snapshot = filamentHeatmapSnapshot($property, '/', 'home-v1', 'desktop', ['document_height' => 1800, 'image_height' => 1800]);

    for ($index = 0; $index < 10; $index++) {
        $consent = filamentHeatmapGrant($property, 'scroll-viewer-' . $index);
        $viewId = '11111111-1111-4111-8111-' . mb_str_pad((string) $index, 12, '0', STR_PAD_LEFT);
        filamentHeatmapEvent($property, $consent, 'custom.engagement.heatmap.reach', filamentHeatmapReach([
            'scroll_y' => 280,
            'reach_bp' => 6000,
            'view_id' => $viewId,
        ]));

        if ($index < 6) {
            filamentHeatmapEvent($property, $consent, 'custom.engagement.heatmap.reach', filamentHeatmapReach([
                'scroll_y' => 1000,
                'reach_bp' => 10000,
                'view_id' => $viewId,
            ]));
        }
    }

    $date = CarbonImmutable::now()->toDateString();
    $url = Heatmaps::getUrl([
        'trackedPropertyId' => $property->id,
        'path' => '/',
        'pageVersion' => 'home-v1',
        'viewport' => HeatmapViewport::Desktop->value,
        'dateFrom' => $date,
        'dateTo' => $date,
        'mapType' => 'scroll',
    ]);

    $this->get($url)->assertOk()
        ->assertSee('Scroll reach')
        ->assertSee('per eligible subject and view')
        ->assertDontSee('consent-backed subject')
        ->assertSee('Not shown')
        ->assertSee('Observed views')
        ->assertSee('signals-heatmap-overlay', false)
        ->assertSee('data-heatmap-kind="scroll"', false)
        ->assertSee('filament-signals/heatmap-snapshots/' . $snapshot->id, false)
        ->assertSee('&quot;reachPercent&quot;:100', false)
        ->assertSee('&quot;startBp&quot;:9500', false)
        ->assertSee('&quot;suppressed&quot;:true', false)
        ->assertDontSee('&quot;views&quot;', false)
        ->assertDontSee('&quot;actors&quot;', false);

    $mismatch = Heatmaps::getUrl([
        'trackedPropertyId' => $property->id,
        'path' => '/',
        'pageVersion' => 'old-v1',
        'viewport' => HeatmapViewport::Desktop->value,
        'dateFrom' => $date,
        'dateTo' => $date,
        'mapType' => 'click',
    ]);

    $this->get($mismatch)->assertOk()
        ->assertSee('not currently approved')
        ->assertDontSee('signals-heatmap-overlay', false);
});

it('clears the failed snapshot state in the same render after retrying capture', function (): void {
    Queue::fake();

    [$owner, $property] = heatmapPanelConfigure('heatmap-retry-panel');
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::HeatmapCapture, static fn (): bool => true);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]]);
    config()->set('filament-signals.features.heatmaps', true);

    $snapshot = filamentHeatmapSnapshot($property, '/', 'home-v1', 'desktop', [
        'status' => PageSnapshotStatus::Failed,
        'failure_code' => 'capture_failed',
        'failed_at' => CarbonImmutable::now(),
        'claim_token' => null,
        'attempts' => 3,
    ]);

    for ($index = 0; $index < 5; $index++) {
        $consent = filamentHeatmapGrant($property, 'retry-state-viewer-' . $index);
        filamentHeatmapEvent($property, $consent, 'custom.engagement.heatmap.point', filamentHeatmapPoint());
    }

    $date = CarbonImmutable::now()->toDateString();

    Livewire::test(Heatmaps::class, [
        'trackedPropertyId' => $property->id,
        'path' => '/',
        'pageVersion' => 'home-v1',
        'viewport' => HeatmapViewport::Desktop->value,
        'dateFrom' => $date,
        'dateTo' => $date,
        'mapType' => 'click',
    ])->assertSee('Background screenshot capture failed')
        ->assertSee('Retry screenshot capture')
        ->call('retryFailedSnapshot')
        ->assertDontSee('Background screenshot capture failed')
        ->assertDontSee('Retry screenshot capture')
        ->assertSee('queued or capturing');

    expect($snapshot->fresh()->status)->toBe(PageSnapshotStatus::Pending);
});
