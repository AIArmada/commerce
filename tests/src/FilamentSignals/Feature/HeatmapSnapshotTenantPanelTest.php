<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTenantPanelTestCase;
use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsPanelUser;
use AIArmada\Commerce\Tests\Signals\Fixtures\FakePageSnapshotRenderer;
use AIArmada\Commerce\Tests\Signals\Fixtures\InMemoryPageSnapshotStorage;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Heatmaps;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotRead;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

require_once __DIR__ . '/../Fixtures/heatmap-fixtures.php';

uses(FilamentSignalsTenantPanelTestCase::class);

it('generates panel-scoped tenant signed snapshot urls and serves them', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    $panel = Filament::getPanel('signals-tenant-test');
    Filament::setCurrentPanel($panel);
    Filament::setTenant($owner);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    config()->set('filament-signals.features.heatmaps', true);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);

    $property = filamentHeatmapProperty('heatmap-access-tenant-panel', $owner);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]]);

    $snapshot = filamentHeatmapSnapshot($property);
    $contents = FakePageSnapshotRenderer::png(1440, 1800);
    $storage = new InMemoryPageSnapshotStorage;
    app()->instance(PageSnapshotStorage::class, $storage);
    $storage->put('signals-private', $snapshot->storage_path, $contents);
    $snapshot->forceFill([
        'checksum' => hash('sha256', $contents),
        'size_bytes' => mb_strlen($contents, '8bit'),
    ])->save();

    $route = Route::getRoutes()->getByName('filament.signals-tenant-test.filament-signals.heatmap-snapshot');

    expect($route)->not->toBeNull()
        ->and($route?->uri())->toBe('signals-tenant-test/{tenant}/filament-signals/heatmap-snapshots/{snapshot}')
        ->and($route?->bindingFieldFor('tenant'))->toBe('email');

    $descriptor = app(PageSnapshotRead::class)->find($snapshot->id);
    $page = app(Heatmaps::class);
    $page->trackedPropertyId = $property->id;
    $url = $page->getSnapshotUrl($descriptor);

    expect($url)->not->toBeNull()
        ->and(parse_url((string) $url, PHP_URL_PATH))->toBe('/signals-tenant-test/' . $owner->email . '/filament-signals/heatmap-snapshots/' . $snapshot->id);

    $this->get((string) $url)->assertOk()
        ->assertHeader('Content-Type', 'image/png');
});

it('generates signed snapshot urls for domain-based tenant panels', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    $panel = Filament::getPanel('signals-domain-tenant-test');
    Filament::setCurrentPanel($panel);
    Filament::setTenant($owner);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    config()->set('filament-signals.features.heatmaps', true);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);

    $property = filamentHeatmapProperty('heatmap-access-domain-tenant', $owner);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]]);

    $snapshot = filamentHeatmapSnapshot($property);
    $contents = FakePageSnapshotRenderer::png(1440, 1800);
    $storage = new InMemoryPageSnapshotStorage;
    app()->instance(PageSnapshotStorage::class, $storage);
    $storage->put('signals-private', $snapshot->storage_path, $contents);
    $snapshot->forceFill([
        'checksum' => hash('sha256', $contents),
        'size_bytes' => mb_strlen($contents, '8bit'),
    ])->save();

    $route = Route::getRoutes()->getByName('filament.signals-domain-tenant-test.filament-signals.heatmap-snapshot');

    expect($route)->not->toBeNull()
        ->and($route?->getDomain())->toBe('{tenant}.example.test');

    $descriptor = app(PageSnapshotRead::class)->find($snapshot->id);
    $page = app(Heatmaps::class);
    $page->trackedPropertyId = $property->id;
    $url = $page->getSnapshotUrl($descriptor);

    expect($url)->not->toBeNull()
        ->and(parse_url((string) $url, PHP_URL_HOST))->toBe((string) $owner->getKey() . '.example.test')
        ->and(parse_url((string) $url, PHP_URL_PATH))->toBe('/signals-domain-tenant-test/filament-signals/heatmap-snapshots/' . $snapshot->id);

    $this->get((string) $url)->assertOk()
        ->assertHeader('Content-Type', 'image/png');
});
