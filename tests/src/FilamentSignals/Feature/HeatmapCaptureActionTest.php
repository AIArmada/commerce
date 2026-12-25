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
use AIArmada\Signals\Features\Ingestion\EntryPoints\Jobs\CapturePageSnapshotJob;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

require_once __DIR__ . '/../Fixtures/heatmap-fixtures.php';

uses(FilamentSignalsPanelTestCase::class);

it('queues an authorized capture, avoids duplicate pending dispatches, and requeues failed snapshots', function (): void {
    Queue::fake();

    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::HeatmapCapture, static fn (): bool => true);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => 'heatmap-capture-panel',
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]]);

    $property = filamentHeatmapProperty('heatmap-capture-panel', $owner);
    $date = CarbonImmutable::now()->toDateString();
    $props = [
        'trackedPropertyId' => $property->id,
        'path' => '/',
        'pageVersion' => 'home-v1',
        'viewport' => HeatmapViewport::Desktop->value,
        'dateFrom' => $date,
        'dateTo' => $date,
        'mapType' => 'click',
    ];

    Livewire::test(Heatmaps::class, $props)
        ->assertActionVisible('captureSnapshot')
        ->callAction('captureSnapshot');

    Queue::assertPushedOn('signals-snapshots', CapturePageSnapshotJob::class);
    expect(Queue::pushed(CapturePageSnapshotJob::class)->count())->toBe(1);
    $snapshot = SignalPageSnapshot::query()->where('tracked_property_id', $property->id)->sole();
    expect($snapshot->status)->toBe(PageSnapshotStatus::Pending)
        ->and($snapshot->owner_id)->toBe($owner->getKey());

    Livewire::test(Heatmaps::class, $props)
        ->callAction('captureSnapshot');
    Queue::assertPushedOn('signals-snapshots', CapturePageSnapshotJob::class);
    expect(Queue::pushed(CapturePageSnapshotJob::class)->count())->toBe(1);

    $snapshot->forceFill([
        'status' => PageSnapshotStatus::Failed,
        'failure_code' => 'capture_failed',
        'failed_at' => CarbonImmutable::now(),
        'claim_token' => null,
        'attempts' => 3,
    ])->save();

    for ($index = 0; $index < 5; $index++) {
        $consent = filamentHeatmapGrant($property, 'retry-viewer-' . $index);
        filamentHeatmapEvent($property, $consent, 'custom.engagement.heatmap.point', filamentHeatmapPoint());
    }

    Livewire::test(Heatmaps::class, $props)
        ->assertSee('Background screenshot capture failed')
        ->assertSee('Retry screenshot capture')
        ->call('retryFailedSnapshot');

    Queue::assertPushedOn('signals-snapshots', CapturePageSnapshotJob::class);
    expect(Queue::pushed(CapturePageSnapshotJob::class)->count())->toBe(2);
    expect($snapshot->fresh()->status)->toBe(PageSnapshotStatus::Pending)
        ->and($snapshot->fresh()->attempts)->toBe(0);
});

it('hides capture controls and rejects direct capture calls without the heatmap capture permission', function (): void {
    Queue::fake();

    $owner = SignalsPanelUser::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('signals-test'));
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::HeatmapCapture, static fn (): bool => false);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => 'heatmap-denied-panel',
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]]);

    $property = filamentHeatmapProperty('heatmap-denied-panel', $owner);
    $date = CarbonImmutable::now()->toDateString();

    Livewire::test(Heatmaps::class, [
        'trackedPropertyId' => $property->id,
        'path' => '/',
        'pageVersion' => 'home-v1',
        'viewport' => HeatmapViewport::Desktop->value,
        'dateFrom' => $date,
        'dateTo' => $date,
        'mapType' => 'click',
    ])->assertActionHidden('captureSnapshot')
        ->assertActionHidden('refreshSnapshot')
        ->call('requestCapture')
        ->assertForbidden();

    Queue::assertNothingPushed();
    expect(SignalPageSnapshot::query()->where('tracked_property_id', $property->id)->exists())->toBeFalse();
});
