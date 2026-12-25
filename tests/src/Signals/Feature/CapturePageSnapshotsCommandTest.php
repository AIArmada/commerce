<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\RequestPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Jobs\CapturePageSnapshotJob;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

uses(SignalsTestCase::class);

afterEach(function (): void {
    CarbonImmutable::setTestNow(null);
});

function captureCmdFreezeRotationDay(): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(20088 * 86400));
}

function captureCmdProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create(['name' => 'Capture ' . $slug, 'slug' => $slug, 'currency' => 'MYR']);
}

/**
 * @param  list<array{property: TrackedProperty, path: string}>  $pages
 */
function captureCmdConfigure(array $pages): void
{
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', array_map(static fn (array $page): array => [
        'property' => $page['property']->slug,
        'origin' => 'https://storefront.example',
        'path' => $page['path'],
        'page_version' => 'home-v1',
    ], $pages));
    config()->set('signals.integrations.browser.heatmaps.snapshots.disk', 'snapshots');
    config()->set('signals.integrations.browser.heatmaps.snapshots.queue', 'signals-snapshots');
}

function captureCmdSnapshot(TrackedProperty $property, string $path, HeatmapViewport $viewport, PageSnapshotStatus $status, ?CarbonImmutable $expiresAt = null, ?CarbonImmutable $updatedAt = null): SignalPageSnapshot
{
    $now = CarbonImmutable::now();
    $snapshot = new SignalPageSnapshot;
    $snapshot->forceFill([
        'tracked_property_id' => $property->id,
        'owner_type' => $property->owner_type,
        'owner_id' => $property->owner_id,
        'path' => $path,
        'page_version' => 'home-v1',
        'viewport_bucket' => $viewport->value,
        'viewport_width' => $viewport->canonicalWidth(),
        'viewport_height' => $viewport->canonicalHeight(),
        'status' => $status,
        'attempts' => $status === PageSnapshotStatus::Ready ? 1 : 0,
        'disk' => $status === PageSnapshotStatus::Ready ? 'snapshots' : null,
        'storage_path' => $status === PageSnapshotStatus::Ready ? 'owners/x/signals/page-snapshots/seed/' . $viewport->value . '.png' : null,
        'image_width' => $status === PageSnapshotStatus::Ready ? $viewport->canonicalWidth() : null,
        'image_height' => $status === PageSnapshotStatus::Ready ? $viewport->canonicalHeight() : null,
        'requested_at' => $now,
        'captured_at' => $status === PageSnapshotStatus::Ready ? $now : null,
        'expires_at' => $expiresAt ?? ($status === PageSnapshotStatus::Ready ? $now->addDays(90) : null),
    ]);
    $snapshot->save();

    if ($updatedAt !== null) {
        $snapshot->timestamps = false;
        $snapshot->forceFill(['updated_at' => $updatedAt]);
        $snapshot->save();
        $snapshot->timestamps = true;
    }

    return $snapshot;
}

function captureCmdSeedReady(TrackedProperty $property, string $path, ?CarbonImmutable $expiresAt = null): void
{
    foreach (HeatmapViewport::cases() as $viewport) {
        captureCmdSnapshot($property, $path, $viewport, PageSnapshotStatus::Ready, $expiresAt);
    }
}

it('does not let healthy ready snapshots consume the dispatch limit', function (): void {
    Queue::fake();
    captureCmdFreezeRotationDay();
    $property = captureCmdProperty('capture-healthy-first');
    captureCmdSeedReady($property, '/healthy');
    captureCmdConfigure([
        ['property' => $property, 'path' => '/healthy'],
        ['property' => $property, 'path' => '/needy'],
    ]);

    $this->artisan('signals:capture-page-snapshots', ['--limit' => 1])->assertExitCode(0);

    $needy = SignalPageSnapshot::query()->where('path', '/needy')->where('viewport_bucket', HeatmapViewport::Mobile->value)->first();

    expect($needy)->not->toBeNull()
        ->and($needy?->status)->toBe(PageSnapshotStatus::Pending)
        ->and(SignalPageSnapshot::query()->where('path', '/healthy')->where('status', PageSnapshotStatus::Ready)->count())->toBe(4);

    Queue::assertPushedOn('signals-snapshots', CapturePageSnapshotJob::class);
    Queue::assertPushed(CapturePageSnapshotJob::class, 1);
    Queue::assertPushed(CapturePageSnapshotJob::class, static fn (CapturePageSnapshotJob $job): bool => $job->snapshotId === $needy?->id);
});

it('continues past a snapshot awaiting deletion and processes later registry entries', function (): void {
    Queue::fake();
    captureCmdFreezeRotationDay();
    $property = captureCmdProperty('capture-deleting-row');
    $deleting = captureCmdSnapshot($property, '/dying', HeatmapViewport::Mobile, PageSnapshotStatus::Deleting);
    captureCmdConfigure([
        ['property' => $property, 'path' => '/dying'],
        ['property' => $property, 'path' => '/later'],
    ]);

    $this->artisan('signals:capture-page-snapshots', ['--limit' => 20])->assertExitCode(0);

    expect(SignalPageSnapshot::query()->whereKey($deleting->id)->first()?->status)->toBe(PageSnapshotStatus::Deleting)
        ->and(SignalPageSnapshot::query()->where('path', '/later')->count())->toBe(4)
        ->and(SignalPageSnapshot::query()->where('path', '/later')->where('status', PageSnapshotStatus::Pending)->count())->toBe(4);

    Queue::assertPushed(CapturePageSnapshotJob::class, static function (CapturePageSnapshotJob $job): bool {
        $snapshot = SignalPageSnapshot::query()->withoutOwnerScope()->whereKey($job->snapshotId)->first();

        return $snapshot?->path === '/later';
    });
});

it('reports dispatch status for healthy, forced and expiring snapshots without changing request behaviour', function (): void {
    Queue::fake();
    $property = captureCmdProperty('capture-request-status');
    captureCmdSeedReady($property, '/healthy');
    captureCmdSeedReady($property, '/expiring', CarbonImmutable::now()->addDays(3));
    captureCmdConfigure([
        ['property' => $property, 'path' => '/healthy'],
        ['property' => $property, 'path' => '/expiring'],
    ]);
    $requests = app(RequestPageSnapshot::class);

    $healthy = $requests->requestWithStatus($property->id, '/healthy', 'home-v1', HeatmapViewport::Desktop);
    expect($healthy['dispatched'])->toBeFalse()
        ->and($healthy['descriptor']->status)->toBe(PageSnapshotStatus::Ready);
    Queue::assertNothingPushed();

    $expiring = $requests->requestWithStatus($property->id, '/expiring', 'home-v1', HeatmapViewport::Desktop);
    expect($expiring['dispatched'])->toBeTrue()
        ->and($expiring['descriptor']->status)->toBe(PageSnapshotStatus::Pending);

    $forced = $requests->requestWithStatus($property->id, '/healthy', 'home-v1', HeatmapViewport::Desktop, true);
    expect($forced['dispatched'])->toBeTrue()
        ->and($forced['descriptor']->status)->toBe(PageSnapshotStatus::Pending);

    $viaRequest = $requests->request($property->id, '/healthy', 'home-v1', HeatmapViewport::Desktop);
    expect($viaRequest->id)->toBe($forced['descriptor']->id);

    Queue::assertPushedOn('signals-snapshots', CapturePageSnapshotJob::class);
    Queue::assertPushed(CapturePageSnapshotJob::class, 2);
});

it('bounds refresh dispatches and pending recovery to the limit', function (): void {
    Queue::fake();
    captureCmdFreezeRotationDay();
    $property = captureCmdProperty('capture-bounded');
    captureCmdConfigure([
        ['property' => $property, 'path' => '/expiring'],
        ['property' => $property, 'path' => '/later'],
    ]);
    captureCmdSeedReady($property, '/expiring', CarbonImmutable::now()->addDays(3));

    $this->artisan('signals:capture-page-snapshots', ['--limit' => 1])->assertExitCode(0);

    Queue::assertPushedOn('signals-snapshots', CapturePageSnapshotJob::class);
    Queue::assertPushed(CapturePageSnapshotJob::class, 1);
    expect(SignalPageSnapshot::query()->where('path', '/later')->count())->toBe(0);
});

it('recovers stale pending snapshots within the remaining limit', function (): void {
    Queue::fake();
    captureCmdFreezeRotationDay();
    $property = captureCmdProperty('capture-pending-recovery');
    captureCmdSeedReady($property, '/healthy');
    captureCmdConfigure([
        ['property' => $property, 'path' => '/healthy'],
    ]);
    $stale = CarbonImmutable::now()->subHour();
    $pendingIds = [];

    foreach (['/queued-a', '/queued-b', '/queued-c'] as $index => $path) {
        $pendingIds[] = captureCmdSnapshot($property, $path, HeatmapViewport::Mobile, PageSnapshotStatus::Pending, null, $stale->subMinutes($index))->id;
    }

    $this->artisan('signals:capture-page-snapshots', ['--limit' => 2])->assertExitCode(0);

    Queue::assertPushedOn('signals-snapshots', CapturePageSnapshotJob::class);
    Queue::assertPushed(CapturePageSnapshotJob::class, 2);
    Queue::assertPushed(CapturePageSnapshotJob::class, static fn (CapturePageSnapshotJob $job): bool => in_array($job->snapshotId, [$pendingIds[0], $pendingIds[1]], true));
});
