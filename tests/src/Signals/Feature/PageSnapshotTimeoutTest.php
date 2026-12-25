<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\Fixtures\FakePageSnapshotRenderer;
use AIArmada\Commerce\Tests\Signals\Fixtures\InMemoryPageSnapshotStorage;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\CapturePageSnapshot;
use AIArmada\Signals\Features\Ingestion\Actions\CleanUpPageSnapshots;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotAdministration;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRenderer;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Jobs\CapturePageSnapshotJob;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function snapshotTimeoutProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create(['name' => 'Timeout ' . $slug, 'slug' => $slug, 'currency' => 'MYR']);
}

function snapshotTimeoutConfigure(TrackedProperty $property): void
{
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]]);
    config()->set('signals.integrations.browser.heatmaps.snapshots.disk', 'snapshots');
    config()->set('signals.integrations.browser.heatmaps.snapshots.queue', 'signals-snapshots');
    config()->set('signals.integrations.browser.heatmaps.snapshots.timeout_seconds', 45);
}

function snapshotTimeoutBind(FakePageSnapshotRenderer $renderer, InMemoryPageSnapshotStorage $storage): void
{
    app()->instance(PageSnapshotRenderer::class, $renderer);
    app()->instance(PageSnapshotStorage::class, $storage);
}

function snapshotTimeoutRequest(TrackedProperty $property): SignalPageSnapshot
{
    $descriptor = app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);

    return SignalPageSnapshot::query()->findOrFail($descriptor->id);
}

function snapshotTimeoutJob(SignalPageSnapshot $snapshot, FakeJob $fakeJob): CapturePageSnapshotJob
{
    $job = new CapturePageSnapshotJob(
        snapshotId: (string) $snapshot->getKey(),
        ownerType: $snapshot->owner_type,
        ownerId: $snapshot->owner_id,
        ownerIsGlobal: $snapshot->owner_type === null && $snapshot->owner_id === null,
    );
    $job->setJob($fakeJob);

    return $job;
}

it('caps the renderer timeout at 60 seconds', function (): void {
    $policy = new HeatmapPagePolicy;

    foreach ([45, 60] as $timeout) {
        config()->set('signals.integrations.browser.heatmaps.snapshots.timeout_seconds', $timeout);
        expect($policy->snapshotTimeoutSeconds())->toBe($timeout);
    }

    foreach ([61, 120] as $timeout) {
        config()->set('signals.integrations.browser.heatmaps.snapshots.timeout_seconds', $timeout);
        expect(fn () => $policy->snapshotTimeoutSeconds())->toThrow(InvalidArgumentException::class);
    }

    expect((new CapturePageSnapshotJob((string) Str::uuid(), null, null, true))->timeout)->toBe(75);
});

it('returns false without rendering while a fresh capture claim is active', function (): void {
    Queue::fake();
    $property = snapshotTimeoutProperty('timeout-fresh-claim');
    snapshotTimeoutConfigure($property);
    $renderer = new FakePageSnapshotRenderer;
    snapshotTimeoutBind($renderer, new InMemoryPageSnapshotStorage);
    $snapshot = snapshotTimeoutRequest($property);

    SignalPageSnapshot::query()->whereKey($snapshot->getKey())->update([
        'status' => PageSnapshotStatus::Capturing->value,
        'attempts' => 1,
        'claim_token' => (string) Str::uuid(),
        'started_at' => CarbonImmutable::now(),
    ]);

    expect(app(CapturePageSnapshot::class)->handle((string) $snapshot->getKey()))->toBeFalse()
        ->and($renderer->calls)->toBe(0)
        ->and(SignalPageSnapshot::query()->findOrFail($snapshot->getKey())->status)->toBe(PageSnapshotStatus::Capturing);
});

it('releases the job for a later retry while a fresh capture claim is active', function (): void {
    Queue::fake();
    $property = snapshotTimeoutProperty('timeout-job-release');
    snapshotTimeoutConfigure($property);
    $renderer = new FakePageSnapshotRenderer;
    snapshotTimeoutBind($renderer, new InMemoryPageSnapshotStorage);
    $snapshot = snapshotTimeoutRequest($property);

    SignalPageSnapshot::query()->whereKey($snapshot->getKey())->update([
        'status' => PageSnapshotStatus::Capturing->value,
        'attempts' => 1,
        'claim_token' => (string) Str::uuid(),
        'started_at' => CarbonImmutable::now(),
    ]);
    $fakeJob = new FakeJob;
    snapshotTimeoutJob($snapshot, $fakeJob)->handle();

    expect($fakeJob->releaseDelay)->toBeInt()
        ->and($fakeJob->releaseDelay)->toBeGreaterThanOrEqual(30)
        ->and($fakeJob->releaseDelay)->toBeLessThanOrEqual(75)
        ->and($renderer->calls)->toBe(0)
        ->and(SignalPageSnapshot::query()->findOrFail($snapshot->getKey())->status)->toBe(PageSnapshotStatus::Capturing);
});

it('recovers a stale capture claim through the job without releasing it', function (): void {
    Queue::fake();
    $property = snapshotTimeoutProperty('timeout-stale-recovery');
    snapshotTimeoutConfigure($property);
    $renderer = new FakePageSnapshotRenderer;
    snapshotTimeoutBind($renderer, new InMemoryPageSnapshotStorage);
    $snapshot = snapshotTimeoutRequest($property);

    SignalPageSnapshot::query()->whereKey($snapshot->getKey())->update([
        'status' => PageSnapshotStatus::Capturing->value,
        'attempts' => 1,
        'claim_token' => (string) Str::uuid(),
        'started_at' => CarbonImmutable::now()->subSeconds(76),
    ]);
    $fakeJob = new FakeJob;
    snapshotTimeoutJob($snapshot, $fakeJob)->handle();

    $row = SignalPageSnapshot::query()->findOrFail($snapshot->getKey());

    expect($fakeJob->releaseDelay)->toBeNull()
        ->and($row->status)->toBe(PageSnapshotStatus::Ready)
        ->and($row->attempts)->toBe(2)
        ->and($renderer->calls)->toBe(1);
});

it('does not release the job for a non-capturing no-op snapshot', function (): void {
    Queue::fake();
    $property = snapshotTimeoutProperty('timeout-ready-noop');
    snapshotTimeoutConfigure($property);
    $renderer = new FakePageSnapshotRenderer;
    snapshotTimeoutBind($renderer, new InMemoryPageSnapshotStorage);
    $snapshot = snapshotTimeoutRequest($property);

    expect(app(CapturePageSnapshot::class)->handle((string) $snapshot->getKey()))->toBeTrue();

    $snapshot->refresh();
    $fakeJob = new FakeJob;
    snapshotTimeoutJob($snapshot, $fakeJob)->handle();

    expect($fakeJob->releaseDelay)->toBeNull()
        ->and($renderer->calls)->toBe(1)
        ->and(SignalPageSnapshot::query()->findOrFail($snapshot->getKey())->status)->toBe(PageSnapshotStatus::Ready);
});

it('clears the previous image when an exhausted stale claim is recovered during capture', function (): void {
    Queue::fake();
    $property = snapshotTimeoutProperty('timeout-stale-exhausted');
    snapshotTimeoutConfigure($property);
    $renderer = new FakePageSnapshotRenderer;
    $storage = new InMemoryPageSnapshotStorage;
    snapshotTimeoutBind($renderer, $storage);
    $snapshot = snapshotTimeoutRequest($property);
    app(CapturePageSnapshot::class)->handle((string) $snapshot->getKey());
    app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop, force: true);

    SignalPageSnapshot::query()->whereKey($snapshot->getKey())->update([
        'status' => PageSnapshotStatus::Capturing->value,
        'attempts' => 3,
        'claim_token' => (string) Str::uuid(),
        'started_at' => CarbonImmutable::now()->subHour(),
    ]);

    expect(app(CapturePageSnapshot::class)->handle((string) $snapshot->getKey()))->toBeFalse()
        ->and($renderer->calls)->toBe(1);

    $row = SignalPageSnapshot::query()->findOrFail($snapshot->getKey());

    expect($row->status)->toBe(PageSnapshotStatus::Failed)
        ->and($row->failure_code)->toBe('capture_abandoned')
        ->and($row->storage_path)->toBeNull()
        ->and($row->disk)->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);
});

it('clears the previous image through cleanup after request recovers an exhausted stale claim', function (): void {
    Queue::fake();
    $property = snapshotTimeoutProperty('timeout-request-stale-exhausted');
    snapshotTimeoutConfigure($property);
    $storage = new InMemoryPageSnapshotStorage;
    snapshotTimeoutBind(new FakePageSnapshotRenderer, $storage);
    $snapshot = snapshotTimeoutRequest($property);
    app(CapturePageSnapshot::class)->handle((string) $snapshot->getKey());
    $oldPath = (string) SignalPageSnapshot::query()->findOrFail($snapshot->getKey())->storage_path;
    app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop, force: true);

    SignalPageSnapshot::query()->whereKey($snapshot->getKey())->update([
        'status' => PageSnapshotStatus::Capturing->value,
        'attempts' => 3,
        'claim_token' => (string) Str::uuid(),
        'started_at' => CarbonImmutable::now()->subHour(),
    ]);
    app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);

    $row = SignalPageSnapshot::query()->findOrFail($snapshot->getKey());

    expect($row->status)->toBe(PageSnapshotStatus::Failed)
        ->and($row->storage_path)->toBe($oldPath)
        ->and($storage->exists('snapshots', $oldPath))->toBeTrue();

    app(CleanUpPageSnapshots::class)->run(100);
    $row->refresh();

    expect($row->status)->toBe(PageSnapshotStatus::Failed)
        ->and($row->storage_path)->toBeNull()
        ->and($row->disk)->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);
});
