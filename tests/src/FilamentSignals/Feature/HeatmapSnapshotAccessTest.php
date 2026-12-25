<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsPanelTestCase;
use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsPanelUser;
use AIArmada\Commerce\Tests\Signals\Fixtures\FakePageSnapshotRenderer;
use AIArmada\Commerce\Tests\Signals\Fixtures\InMemoryPageSnapshotStorage;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Fixtures/heatmap-fixtures.php';

uses(FilamentSignalsPanelTestCase::class);

it('serves ready snapshot images through short-lived signed authenticated panel routes with private headers', function (): void {
    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    $panel = Filament::getPanel('signals-test');
    Filament::setCurrentPanel($panel);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    config()->set('filament-signals.features.heatmaps', true);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);

    $property = filamentHeatmapProperty('heatmap-access-panel', $owner);
    $pages = [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]];
    config()->set('signals.integrations.browser.heatmaps.pages', $pages);

    $snapshot = filamentHeatmapSnapshot($property);
    $contents = FakePageSnapshotRenderer::png(1440, 1800);
    $storage = new InMemoryPageSnapshotStorage;
    app()->instance(PageSnapshotStorage::class, $storage);
    $storage->put('signals-private', $snapshot->storage_path, $contents);
    $snapshot->forceFill([
        'checksum' => hash('sha256', $contents),
        'size_bytes' => mb_strlen($contents, '8bit'),
    ])->save();

    $routeName = 'filament.signals-test.filament-signals.heatmap-snapshot';

    $snapshotRoute = Route::getRoutes()->getByName($routeName);

    expect($snapshotRoute)->not->toBeNull()
        ->and($snapshotRoute?->uri())->toBe('signals-test/filament-signals/heatmap-snapshots/{snapshot}')
        ->and($snapshotRoute?->gatherMiddleware())->toContain('signed')
        ->and($snapshotRoute?->gatherMiddleware())->toContain('panel:signals-test');

    $signed = URL::temporarySignedRoute($routeName, CarbonImmutable::now()->addMinute(), [
        'snapshot' => $snapshot->id,
        'property' => $property->id,
    ]);
    expect(parse_url($signed, PHP_URL_PATH))->toStartWith('/signals-test/filament-signals/heatmap-snapshots/');

    $response = $this->get($signed);
    $response->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $response->headers->get('Cache-Control'))->toContain('private')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getContent())->toBe($contents)
        ->and((string) $response->headers->get('Content-Disposition'))->not->toContain($snapshot->storage_path)
        ->and($response->getContent())->not->toContain($snapshot->storage_path);

    config()->set('filament-signals.features.heatmaps', false);
    $this->get($signed)->assertNotFound();
    config()->set('filament-signals.features.heatmaps', true);

    config()->set('signals.integrations.browser.heatmaps.enabled', false);
    $this->get($signed)->assertNotFound();
    config()->set('signals.integrations.browser.heatmaps.enabled', true);

    $unsigned = URL::route($routeName, ['snapshot' => $snapshot->id, 'property' => $property->id]);
    $this->get($unsigned)->assertForbidden();

    $tampered = $signed . '&property=' . Str::uuid();
    $this->get($tampered)->assertForbidden();

    $wrongProperty = URL::temporarySignedRoute($routeName, CarbonImmutable::now()->addMinute(), [
        'snapshot' => $snapshot->id,
        'property' => Str::uuid(),
    ]);
    $this->get($wrongProperty)->assertNotFound();

    $missingSnapshot = URL::temporarySignedRoute($routeName, CarbonImmutable::now()->addMinute(), [
        'snapshot' => Str::uuid(),
        'property' => $property->id,
    ]);
    $this->get($missingSnapshot)->assertNotFound();

    $expired = URL::temporarySignedRoute($routeName, CarbonImmutable::now()->subMinute(), [
        'snapshot' => $snapshot->id,
        'property' => $property->id,
    ]);
    $this->get($expired)->assertForbidden();

    Gate::define(SignalPermission::ReportView, static fn (): bool => false);
    $this->get($signed)->assertForbidden();
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);

    auth()->logout();
    $this->get($signed)->assertRedirect($panel->getLoginUrl());
    $this->actingAs($owner);
    Filament::setCurrentPanel($panel);

    $other = SignalsPanelUser::query()->create([
        'name' => 'Other Heatmap Owner',
        'email' => 'other-heatmap@signals.test',
        'password' => 'secret',
    ]);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($other));
    $this->get($signed)->assertNotFound();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $snapshot->forceFill(['expires_at' => CarbonImmutable::now()->subDay()])->save();
    $this->get($signed)->assertNotFound();
    $snapshot->forceFill(['expires_at' => CarbonImmutable::now()->addDay(), 'status' => PageSnapshotStatus::Failed])->save();
    $this->get($signed)->assertNotFound();
    $snapshot->forceFill(['status' => PageSnapshotStatus::Ready])->save();

    config()->set('signals.integrations.browser.heatmaps.pages', []);
    $this->get($signed)->assertNotFound();
    config()->set('signals.integrations.browser.heatmaps.pages', $pages);

    $property->forceFill(['is_active' => false])->save();
    $this->get($signed)->assertNotFound();
    $property->forceFill(['is_active' => true, 'type' => 'mobile-app'])->save();
    $this->get($signed)->assertNotFound();
    $property->forceFill(['type' => 'website'])->save();
    $this->get($signed)->assertOk();

    $storage->put('signals-private', $snapshot->storage_path, 'corrupted-bytes');
    $corrupt = $this->get($signed);
    $corrupt->assertNotFound();
    expect((string) $corrupt->getContent())->not->toContain($snapshot->storage_path);
});
