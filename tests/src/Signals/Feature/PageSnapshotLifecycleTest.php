<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\Fixtures\FakePageSnapshotRenderer;
use AIArmada\Commerce\Tests\Signals\Fixtures\InMemoryPageSnapshotStorage;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerReference;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\CapturePageSnapshot;
use AIArmada\Signals\Features\Ingestion\Actions\CleanUpPageSnapshots;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Actions\RequestPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotAdministration;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotRead;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRenderer;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRequest;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;
use AIArmada\Signals\Features\Ingestion\Contracts\RenderedPageSnapshot;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Jobs\CapturePageSnapshotJob;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function pageSnapshotProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create(['name' => 'Snapshots ' . $slug, 'slug' => $slug, 'currency' => 'MYR']);
}

function pageSnapshotConfigure(TrackedProperty $property, string $path = '/', string $version = 'home-v1'): void
{
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => $path,
        'page_version' => $version,
    ]]);
    config()->set('signals.integrations.browser.heatmaps.snapshots.disk', 'snapshots');
    config()->set('signals.integrations.browser.heatmaps.snapshots.queue', 'signals-snapshots');
}

function pageSnapshotBindRenderer(FakePageSnapshotRenderer $renderer, PageSnapshotStorage $storage): void
{
    app()->instance(PageSnapshotRenderer::class, $renderer);
    app()->instance(PageSnapshotStorage::class, $storage);
}

/**
 * @return array{0: TrackedProperty, 1: SignalPageSnapshot}
 */
function pageSnapshotReadyRow(string $slug, PageSnapshotStorage $storage): array
{
    $property = pageSnapshotProperty($slug);
    pageSnapshotConfigure($property);
    pageSnapshotBindRenderer(new FakePageSnapshotRenderer, $storage);
    $descriptor = app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    app(CapturePageSnapshot::class)->handle($descriptor->id);

    return [$property, SignalPageSnapshot::query()->findOrFail($descriptor->id)];
}

function pageSnapshotPngResult(PageSnapshotRequest $request): RenderedPageSnapshot
{
    $contents = FakePageSnapshotRenderer::png($request->viewportWidth, $request->viewportHeight);

    return new RenderedPageSnapshot(
        contents: $contents,
        width: $request->viewportWidth,
        height: $request->viewportHeight,
        documentWidth: $request->viewportWidth,
        documentHeight: $request->viewportHeight,
        checksum: hash('sha256', $contents),
        sizeBytes: mb_strlen($contents, '8bit'),
        elementBounds: ['hero' => ['x' => 10, 'y' => 20, 'width' => 100, 'height' => 50]],
    );
}

final class InterleavingPageSnapshotStorage implements PageSnapshotStorage
{
    /** @var null|Closure(): void */
    public ?Closure $beforeFiles = null;

    /** @var array<string, int> */
    public array $deleteFailures = [];

    public function __construct(private readonly InMemoryPageSnapshotStorage $inner) {}

    public function put(string $disk, string $path, string $contents): bool
    {
        return $this->inner->put($disk, $path, $contents);
    }

    public function get(string $disk, string $path): ?string
    {
        return $this->inner->get($disk, $path);
    }

    public function exists(string $disk, string $path): bool
    {
        return $this->inner->exists($disk, $path);
    }

    public function delete(string $disk, string $path): bool
    {
        if (($this->deleteFailures[$path] ?? 0) > 0) {
            $this->deleteFailures[$path]--;

            return false;
        }

        return $this->inner->delete($disk, $path);
    }

    public function files(string $disk, string $directory): array
    {
        if ($this->beforeFiles !== null) {
            $callback = $this->beforeFiles;
            $this->beforeFiles = null;
            $callback();
        }

        return $this->inner->files($disk, $directory);
    }

    public function deleteDirectory(string $disk, string $directory): bool
    {
        return $this->inner->deleteDirectory($disk, $directory);
    }
}

function pageSnapshotRemovePropertyRow(TrackedProperty $property): void
{
    TrackedProperty::query()->withoutOwnerScope()->whereKey($property->id)->delete();
}

it('requests, captures, publishes, supersedes and serves page snapshots with private owner-scoped paths', function (): void {
    Queue::fake();
    $property = pageSnapshotProperty('snapshot-lifecycle');
    pageSnapshotConfigure($property);
    $renderer = new FakePageSnapshotRenderer;
    $storage = new InMemoryPageSnapshotStorage;
    pageSnapshotBindRenderer($renderer, $storage);

    $descriptor = app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);

    expect($descriptor->status)->toBe(PageSnapshotStatus::Pending)
        ->and($descriptor->viewport)->toBe(HeatmapViewport::Desktop)
        ->and($descriptor->viewportWidth)->toBe(1440)
        ->and($descriptor->viewportHeight)->toBe(900);

    Queue::assertPushedOn('signals-snapshots', CapturePageSnapshotJob::class, static fn (CapturePageSnapshotJob $job): bool => $job->snapshotId === $descriptor->id);

    $capture = app(CapturePageSnapshot::class);
    $capture->handle($descriptor->id);

    $row = SignalPageSnapshot::query()->findOrFail($descriptor->id);
    $read = app(PageSnapshotRead::class);
    $found = $read->find($descriptor->id);
    $image = $read->image($descriptor->id);

    expect($row->status)->toBe(PageSnapshotStatus::Ready)
        ->and($row->attempts)->toBe(1)
        ->and($row->claim_token)->toBeNull()
        ->and($row->failure_code)->toBeNull()
        ->and($row->image_width)->toBe(1440)
        ->and($row->image_height)->toBe(900)
        ->and($row->element_bounds)->toBe(['hero' => ['x' => 10, 'y' => 20, 'width' => 100, 'height' => 50]])
        ->and($row->disk)->toBe('snapshots')
        ->and($row->storage_path)->toStartWith('owners/')
        ->and($row->storage_path)->toContain('signals/page-snapshots/' . $row->id . '/')
        ->and($row->checksum)->toBe(hash('sha256', FakePageSnapshotRenderer::png(1440, 900)))
        ->and($row->expires_at?->toDateString())->toBe(CarbonImmutable::now()->addDays(90)->toDateString())
        ->and($found?->isReady())->toBeTrue()
        ->and($image)->toBe(FakePageSnapshotRenderer::png(1440, 900))
        ->and($storage->allPaths('snapshots'))->toHaveCount(1)
        ->and($renderer->calls)->toBe(1);

    $unwrap = OwnerFilesystem::path(OwnerReference::fromTypeAndId($property->owner_type, $property->owner_id), 'signals/page-snapshots/' . $row->id);
    expect($row->storage_path)->toStartWith($unwrap . '/');

    $keeper = app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    expect($keeper->id)->toBe($descriptor->id)
        ->and($keeper->status)->toBe(PageSnapshotStatus::Ready);

    $refreshed = app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop, true);
    expect($refreshed->status)->toBe(PageSnapshotStatus::Pending)
        ->and($refreshed->id)->toBe($descriptor->id);

    $capture->handle($refreshed->id);
    $row->refresh();

    expect($row->status)->toBe(PageSnapshotStatus::Ready)
        ->and($row->attempts)->toBe(1)
        ->and($storage->allPaths('snapshots'))->toHaveCount(1)
        ->and($storage->allPaths('snapshots')[0])->toBe($row->storage_path)
        ->and($renderer->calls)->toBe(2);
});

it('requeues failures twice and marks the snapshot failed after bounded attempts', function (): void {
    Queue::fake();
    $property = pageSnapshotProperty('snapshot-failure');
    pageSnapshotConfigure($property);
    $renderer = new FakePageSnapshotRenderer(static fn (): never => throw new RuntimeException('snapshot_version_mismatch'));
    $storage = new InMemoryPageSnapshotStorage;
    pageSnapshotBindRenderer($renderer, $storage);
    $descriptor = app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    $capture = app(CapturePageSnapshot::class);

    foreach ([1, 2] as $attempt) {
        try {
            $capture->handle($descriptor->id);
            $this->fail('Expected capture failure.');
        } catch (RuntimeException) {
        }

        $row = SignalPageSnapshot::query()->findOrFail($descriptor->id);
        expect($row->status)->toBe(PageSnapshotStatus::Pending)
            ->and($row->attempts)->toBe($attempt)
            ->and($row->claim_token)->toBeNull();
    }

    try {
        $capture->handle($descriptor->id);
        $this->fail('Expected final capture failure.');
    } catch (RuntimeException) {
    }

    $row = SignalPageSnapshot::query()->findOrFail($descriptor->id);
    expect($row->status)->toBe(PageSnapshotStatus::Failed)
        ->and($row->attempts)->toBe(3)
        ->and($row->failure_code)->toBe('snapshot_version_mismatch')
        ->and($row->claim_token)->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);

    $retry = app(PageSnapshotAdministration::class)->retry($descriptor->id);
    expect($retry->status)->toBe(PageSnapshotStatus::Pending)
        ->and($retry->attempts)->toBe(0);

    Queue::assertPushed(CapturePageSnapshotJob::class, 2);
});

it('recovers stale capture claims and cleans up expired, pruned and property-deleted snapshots', function (): void {
    Queue::fake();
    $property = pageSnapshotProperty('snapshot-cleanup');
    pageSnapshotConfigure($property);
    $renderer = new FakePageSnapshotRenderer;
    $storage = new InMemoryPageSnapshotStorage;
    pageSnapshotBindRenderer($renderer, $storage);
    $requests = app(PageSnapshotAdministration::class);
    $capture = app(CapturePageSnapshot::class);

    $stale = $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    SignalPageSnapshot::query()->whereKey($stale->id)->update([
        'status' => PageSnapshotStatus::Capturing->value,
        'attempts' => 1,
        'claim_token' => (string) Str::uuid(),
        'started_at' => CarbonImmutable::now()->subHour(),
    ]);
    $capture->handle($stale->id);
    expect(SignalPageSnapshot::query()->findOrFail($stale->id)->status)->toBe(PageSnapshotStatus::Ready)
        ->and(SignalPageSnapshot::query()->findOrFail($stale->id)->attempts)->toBe(2);

    $expired = $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    $capture->handle($expired->id);
    SignalPageSnapshot::query()->whereKey($expired->id)->update(['expires_at' => CarbonImmutable::now()->subSecond()]);
    app(PageSnapshotRead::class)->find($expired->id);

    expect(app(PageSnapshotRead::class)->image($expired->id))->toBeNull();

    $cleanup = app(CleanUpPageSnapshots::class);
    $first = $cleanup->run(100);

    expect($first['expired'])->toBeGreaterThanOrEqual(1)
        ->and($first['deleted'])->toBeGreaterThanOrEqual(1)
        ->and(SignalPageSnapshot::query()->find($expired->id))->toBeNull();

    $pruned = $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    $capture->handle($pruned->id);
    SignalPageSnapshot::query()->whereKey($pruned->id)->update(['captured_at' => CarbonImmutable::now()->subDays(91)]);
    app(PruneSignalTelemetry::class)->run();
    expect(SignalPageSnapshot::query()->findOrFail($pruned->id)->status)->toBe(PageSnapshotStatus::Deleting);

    $cleanup->run(100);
    expect(SignalPageSnapshot::query()->find($pruned->id))->toBeNull();

    $deletedProperty = pageSnapshotProperty('snapshot-property-delete');
    pageSnapshotConfigure($deletedProperty);
    $orphan = $requests->request($deletedProperty->id, '/', 'home-v1', HeatmapViewport::Desktop);
    $capture->handle($orphan->id);
    $deletedProperty->delete();

    expect(SignalPageSnapshot::query()->withoutOwnerScope()->findOrFail($orphan->id)->status)->toBe(PageSnapshotStatus::Deleting);

    $cleanup->run(100);
    expect(SignalPageSnapshot::query()->withoutOwnerScope()->find($orphan->id))->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);
});

it('deletes orphaned ready snapshots once the tracked property row is gone', function (): void {
    Queue::fake();
    $storage = new InMemoryPageSnapshotStorage;
    [$property, $row] = pageSnapshotReadyRow('snapshot-orphan-ready', $storage);
    $cleanup = app(CleanUpPageSnapshots::class);

    expect($row->status)->toBe(PageSnapshotStatus::Ready)
        ->and($storage->allPaths('snapshots'))->toHaveCount(1);

    $cleanup->run(100);

    expect(SignalPageSnapshot::query()->findOrFail($row->id)->status)->toBe(PageSnapshotStatus::Ready)
        ->and($storage->allPaths('snapshots'))->toHaveCount(1);

    pageSnapshotRemovePropertyRow($property);

    expect(TrackedProperty::query()->withoutOwnerScope()->find($property->id))->toBeNull()
        ->and(SignalPageSnapshot::query()->findOrFail($row->id)->status)->toBe(PageSnapshotStatus::Ready);

    $result = $cleanup->run(100);

    expect($result['orphans'])->toBeGreaterThanOrEqual(1)
        ->and($result['deleted'])->toBeGreaterThanOrEqual(1)
        ->and(SignalPageSnapshot::query()->withoutOwnerScope()->find($row->id))->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);
});

it('deletes orphaned failed and deleting snapshots once the tracked property row is gone', function (): void {
    Queue::fake();
    $storage = new InMemoryPageSnapshotStorage;

    [$failedProperty, $failed] = pageSnapshotReadyRow('snapshot-orphan-failed', $storage);
    SignalPageSnapshot::query()->whereKey($failed->id)->update([
        'status' => PageSnapshotStatus::Failed->value,
        'claim_token' => null,
        'failed_at' => CarbonImmutable::now()->subHour(),
    ]);
    pageSnapshotRemovePropertyRow($failedProperty);

    app(CleanUpPageSnapshots::class)->run(100);

    expect(SignalPageSnapshot::query()->withoutOwnerScope()->find($failed->id))->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);

    [$deletingProperty, $deleting] = pageSnapshotReadyRow('snapshot-orphan-deleting', $storage);
    $deleting->beginDeletion(CarbonImmutable::now());
    $deleting->save();
    pageSnapshotRemovePropertyRow($deletingProperty);

    app(CleanUpPageSnapshots::class)->run(100);

    expect(SignalPageSnapshot::query()->withoutOwnerScope()->find($deleting->id))->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);
});

it('deletes stale capturing orphan snapshots but leaves fresh capturing rows alone', function (): void {
    Queue::fake();
    $storage = new InMemoryPageSnapshotStorage;
    [$property, $row] = pageSnapshotReadyRow('snapshot-orphan-capturing', $storage);
    SignalPageSnapshot::query()->whereKey($row->id)->update([
        'status' => PageSnapshotStatus::Capturing->value,
        'attempts' => 1,
        'claim_token' => (string) Str::uuid(),
        'failure_code' => null,
        'failed_at' => null,
        'started_at' => CarbonImmutable::now(),
    ]);
    pageSnapshotRemovePropertyRow($property);
    $cleanup = app(CleanUpPageSnapshots::class);

    $cleanup->run(100);

    expect(SignalPageSnapshot::query()->findOrFail($row->id)->status)->toBe(PageSnapshotStatus::Capturing)
        ->and($storage->allPaths('snapshots'))->toHaveCount(1);

    SignalPageSnapshot::query()->whereKey($row->id)->update(['started_at' => CarbonImmutable::now()->subHour()]);

    $cleanup->run(100);

    expect(SignalPageSnapshot::query()->withoutOwnerScope()->find($row->id))->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);
});

it('does not overwrite failed_at when deletion begins', function (): void {
    Queue::fake();
    $storage = new InMemoryPageSnapshotStorage;
    [, $row] = pageSnapshotReadyRow('snapshot-deletion-failed-at', $storage);

    expect($row->failed_at)->toBeNull();

    $row->beginDeletion(CarbonImmutable::now());

    expect($row->status)->toBe(PageSnapshotStatus::Deleting)
        ->and($row->failed_at)->toBeNull();

    $failedAt = CarbonImmutable::now()->subHour()->startOfSecond();
    $row->forceFill(['status' => PageSnapshotStatus::Failed, 'failed_at' => $failedAt]);
    $row->beginDeletion($failedAt->addDay());

    expect($row->status)->toBe(PageSnapshotStatus::Deleting)
        ->and($row->failed_at?->equalTo($failedAt))->toBeTrue();
});

it('fails closed on unapproved pages, disabled heatmaps, inactive properties and cross-owner access', function (): void {
    Queue::fake();
    $property = pageSnapshotProperty('snapshot-policy');
    pageSnapshotConfigure($property);
    $renderer = new FakePageSnapshotRenderer;
    $storage = new InMemoryPageSnapshotStorage;
    pageSnapshotBindRenderer($renderer, $storage);
    $requests = app(PageSnapshotAdministration::class);

    expect(fn () => $requests->request($property->id, '/unapproved', 'home-v1', HeatmapViewport::Desktop))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $requests->request($property->id, '/', 'home-v2', HeatmapViewport::Desktop))->toThrow(InvalidArgumentException::class);

    $property->forceFill(['is_active' => false])->save();
    expect(fn () => $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop))->toThrow(InvalidArgumentException::class);
    $property->forceFill(['is_active' => true])->save();

    $descriptor = $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    app(CapturePageSnapshot::class)->handle($descriptor->id);

    $other = User::query()->create(['name' => 'Other', 'email' => 'snapshot-other@example.test', 'password' => 'secret']);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($other));
    expect(app(PageSnapshotRead::class)->find($descriptor->id))->toBeNull()
        ->and(app(PageSnapshotRead::class)->image($descriptor->id))->toBeNull()
        ->and(fn () => $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop))->toThrow(InvalidArgumentException::class);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($property->owner_type === null ? $other : User::query()->findOrFail($property->owner_id)));
    config()->set('signals.integrations.browser.heatmaps.enabled', false);
    expect(fn () => $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop))->toThrow(InvalidArgumentException::class);
});

it('keeps shared screenshot baselines independent of visitor consent withdrawal', function (): void {
    Queue::fake();
    $property = pageSnapshotProperty('snapshot-shared-baseline');
    pageSnapshotConfigure($property);
    pageSnapshotBindRenderer(new FakePageSnapshotRenderer, $storage = new InMemoryPageSnapshotStorage);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'withdrawing-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    $descriptor = app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    app(CapturePageSnapshot::class)->handle($descriptor->id);
    app(ManageSignalConsent::class)->withdraw($property->id, 'withdrawing-subject');

    expect(app(PageSnapshotRead::class)->image($descriptor->id))->toBe(FakePageSnapshotRenderer::png(1440, 900))
        ->and(app(PageSnapshotRead::class)->find($descriptor->id)?->isReady())->toBeTrue()
        ->and($storage->allPaths('snapshots'))->toHaveCount(1);
    expect($token)->toBeString();
});

it('keeps generated snapshot paths deterministic for the owner scope', function (): void {
    expect(fn () => app(CapturePageSnapshot::class)->handle('not-a-uuid'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(RequestPageSnapshot::class)->request('not-a-uuid', '/', 'home-v1', HeatmapViewport::Desktop))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(CapturePageSnapshot::class)->handle((string) Str::uuid()))->not->toThrow(SignalConsentDenied::class);
});

it('removes the superseded image and metadata when a forced refresh exhausts all attempts', function (): void {
    Queue::fake();
    $property = pageSnapshotProperty('snapshot-failed-refresh');
    pageSnapshotConfigure($property);
    $storage = new InMemoryPageSnapshotStorage;
    pageSnapshotBindRenderer(new FakePageSnapshotRenderer, $storage);
    $requests = app(PageSnapshotAdministration::class);
    $descriptor = $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop);
    app(CapturePageSnapshot::class)->handle($descriptor->id);

    expect($storage->allPaths('snapshots'))->toHaveCount(1);

    app()->instance(PageSnapshotRenderer::class, new FakePageSnapshotRenderer(static function (): never {
        throw new RuntimeException('snapshot_version_mismatch');
    }));
    $descriptor = $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop, force: true);
    $capture = app(CapturePageSnapshot::class);

    for ($attempt = 0; $attempt < 3; $attempt++) {
        expect(fn () => $capture->handle($descriptor->id))->toThrow(RuntimeException::class);
    }

    $row = SignalPageSnapshot::query()->findOrFail($descriptor->id);

    expect($row->status)->toBe(PageSnapshotStatus::Failed)
        ->and($row->attempts)->toBe(3)
        ->and($row->failure_code)->toBe('snapshot_version_mismatch')
        ->and($row->storage_path)->toBeNull()
        ->and($row->disk)->toBeNull()
        ->and($row->image_width)->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);
});

it('does not delete a newly published or in-progress file during the ready orphan sweep', function (): void {
    Queue::fake();
    $inner = new InMemoryPageSnapshotStorage;
    $storage = new InterleavingPageSnapshotStorage($inner);
    [, $row] = pageSnapshotReadyRow('snapshot-sweep-race', $storage);
    $oldPath = (string) $row->storage_path;
    $directory = dirname($oldPath);
    $newPath = $directory . '/' . Str::uuid() . '.png';
    $orphanPath = $directory . '/' . Str::uuid() . '.png';
    $inner->put('snapshots', $newPath, 'new');
    $inner->put('snapshots', $orphanPath, 'orphan');

    $storage->beforeFiles = static function () use ($row, $newPath): void {
        SignalPageSnapshot::query()->whereKey($row->id)->update(['storage_path' => $newPath]);
    };

    app(CleanUpPageSnapshots::class)->run(100);

    expect($inner->exists('snapshots', $newPath))->toBeTrue();

    $result = app(CleanUpPageSnapshots::class)->run(100);

    expect($result['orphans'])->toBeGreaterThanOrEqual(2)
        ->and($inner->allPaths('snapshots'))->toBe([$newPath])
        ->and(SignalPageSnapshot::query()->findOrFail($row->id)->storage_path)->toBe($newPath);

    $attemptPath = $directory . '/' . Str::uuid() . '.png';
    $inner->put('snapshots', $attemptPath, 'attempt');
    $storage->beforeFiles = static function () use ($row): void {
        SignalPageSnapshot::query()->whereKey($row->id)->update([
            'status' => PageSnapshotStatus::Capturing->value,
            'attempts' => 1,
            'claim_token' => (string) Str::uuid(),
            'started_at' => CarbonImmutable::now(),
        ]);
    };

    app(CleanUpPageSnapshots::class)->run(100);

    expect($inner->exists('snapshots', $attemptPath))->toBeTrue()
        ->and($inner->exists('snapshots', $newPath))->toBeTrue();
});

it('removes the previous image when publish-time property revalidation fails', function (): void {
    Queue::fake();
    $storage = new InMemoryPageSnapshotStorage;
    [$property, $row] = pageSnapshotReadyRow('snapshot-publish-property', $storage);
    $requests = app(PageSnapshotAdministration::class);
    $refreshed = $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop, force: true);

    app()->instance(PageSnapshotRenderer::class, new FakePageSnapshotRenderer(static function (PageSnapshotRequest $request) use ($property): RenderedPageSnapshot {
        TrackedProperty::query()->whereKey($property->id)->update(['is_active' => false]);

        return pageSnapshotPngResult($request);
    }));

    expect(app(CapturePageSnapshot::class)->handle($refreshed->id))->toBeTrue();

    $row->refresh();

    expect($row->status)->toBe(PageSnapshotStatus::Failed)
        ->and($row->failure_code)->toBe('property_unavailable')
        ->and($row->storage_path)->toBeNull()
        ->and($row->disk)->toBeNull()
        ->and($row->image_width)->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);
});

it('removes the previous image when publish-time policy revalidation fails', function (): void {
    Queue::fake();
    $storage = new InMemoryPageSnapshotStorage;
    [$property, $row] = pageSnapshotReadyRow('snapshot-publish-policy', $storage);
    $requests = app(PageSnapshotAdministration::class);
    $refreshed = $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop, force: true);

    app()->instance(PageSnapshotRenderer::class, new FakePageSnapshotRenderer(static function (PageSnapshotRequest $request) use ($property): RenderedPageSnapshot {
        config()->set('signals.integrations.browser.heatmaps.pages', [[
            'property' => $property->slug,
            'origin' => 'https://storefront.example',
            'path' => '/changed',
            'page_version' => 'home-v1',
        ]]);

        return pageSnapshotPngResult($request);
    }));

    expect(app(CapturePageSnapshot::class)->handle($refreshed->id))->toBeTrue();

    $row->refresh();

    expect($row->status)->toBe(PageSnapshotStatus::Failed)
        ->and($row->failure_code)->toBe('policy_unavailable')
        ->and($row->storage_path)->toBeNull()
        ->and($row->disk)->toBeNull()
        ->and($row->image_width)->toBeNull()
        ->and($storage->allPaths('snapshots'))->toBe([]);
});

it('keeps failed snapshot metadata for cleanup retry when storage deletion fails', function (): void {
    Queue::fake();
    $inner = new InMemoryPageSnapshotStorage;
    $storage = new InterleavingPageSnapshotStorage($inner);
    [$property, $row] = pageSnapshotReadyRow('snapshot-delete-retry', $storage);
    $oldPath = (string) $row->storage_path;
    $requests = app(PageSnapshotAdministration::class);
    $refreshed = $requests->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop, force: true);

    app()->instance(PageSnapshotRenderer::class, new FakePageSnapshotRenderer(static function (PageSnapshotRequest $request) use ($property): RenderedPageSnapshot {
        TrackedProperty::query()->whereKey($property->id)->update(['is_active' => false]);

        return pageSnapshotPngResult($request);
    }));
    $storage->deleteFailures[$oldPath] = 2;

    app(CapturePageSnapshot::class)->handle($refreshed->id);
    $row->refresh();

    expect($row->status)->toBe(PageSnapshotStatus::Failed)
        ->and($row->storage_path)->toBe($oldPath)
        ->and($inner->exists('snapshots', $oldPath))->toBeTrue();

    $first = app(CleanUpPageSnapshots::class)->run(100);
    $row->refresh();

    expect($first['retry'])->toBeGreaterThanOrEqual(1)
        ->and($row->storage_path)->toBe($oldPath)
        ->and($inner->exists('snapshots', $oldPath))->toBeTrue();

    app(CleanUpPageSnapshots::class)->run(100);
    $row->refresh();

    expect($row->status)->toBe(PageSnapshotStatus::Failed)
        ->and($row->storage_path)->toBeNull()
        ->and($row->disk)->toBeNull()
        ->and($inner->allPaths('snapshots'))->toBe([]);
});

it('does not expire a freshly requested refresh of an old ready snapshot', function (): void {
    Queue::fake();
    $storage = new InMemoryPageSnapshotStorage;
    [$property, $row] = pageSnapshotReadyRow('snapshot-fresh-refresh', $storage);
    $oldCapturedAt = CarbonImmutable::now()->subDays(120)->startOfSecond();
    SignalPageSnapshot::query()->whereKey($row->id)->update(['captured_at' => $oldCapturedAt]);

    $refreshed = app(PageSnapshotAdministration::class)->request($property->id, '/', 'home-v1', HeatmapViewport::Desktop, force: true);
    $pending = SignalPageSnapshot::query()->findOrFail($refreshed->id);

    expect($pending->status)->toBe(PageSnapshotStatus::Pending)
        ->and($pending->captured_at?->lessThan(CarbonImmutable::now()->subDays(90)))->toBeTrue()
        ->and($pending->requested_at->greaterThan(CarbonImmutable::now()->subMinute()))->toBeTrue();

    $expired = app(CleanUpPageSnapshots::class)->expireProperty($property, CarbonImmutable::now()->subDays(90));

    expect($expired)->toBe(0)
        ->and(SignalPageSnapshot::query()->findOrFail($row->id)->status)->toBe(PageSnapshotStatus::Pending);
});
