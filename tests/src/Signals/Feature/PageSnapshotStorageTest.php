<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\Fixtures\FakePageSnapshotRenderer;
use AIArmada\Commerce\Tests\Signals\Fixtures\InMemoryPageSnapshotStorage;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotRead;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;
use AIArmada\Signals\Features\Ingestion\Drivers\LaravelPageSnapshotStorage;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\PageSnapshotValidator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

it('writes, reads, lists and deletes privately stored snapshot files', function (): void {
    Storage::fake('signals-private');
    $owner = User::query()->firstOrFail();
    $storage = new LaravelPageSnapshotStorage;
    $path = OwnerFilesystem::path($owner, 'signals/page-snapshots/snapshot-a/capture-a.png');
    $contents = FakePageSnapshotRenderer::png(1440, 900);

    expect($storage->put('signals-private', $path, $contents))->toBeTrue()
        ->and($storage->exists('signals-private', $path))->toBeTrue()
        ->and($storage->get('signals-private', $path))->toBe($contents)
        ->and($storage->files('signals-private', dirname($path)))->toBe([$path])
        ->and($storage->get('signals-private', $path . '.missing'))->toBeNull();

    $second = OwnerFilesystem::path($owner, 'signals/page-snapshots/snapshot-a/capture-b.png');
    $storage->put('signals-private', $second, $contents);

    expect($storage->delete('signals-private', $path))->toBeTrue()
        ->and($storage->exists('signals-private', $path))->toBeFalse()
        ->and($storage->files('signals-private', dirname($path)))->toBe([$second])
        ->and($storage->deleteDirectory('signals-private', dirname($path)))->toBeTrue()
        ->and($storage->files('signals-private', dirname($path)))->toBe([]);
});

it('scopes snapshot storage paths by owner', function (): void {
    $first = User::query()->firstOrFail();
    $second = User::query()->create(['name' => 'Second Owner', 'email' => 'storage-second@example.test', 'password' => 'secret']);

    $firstPath = OwnerFilesystem::path($first, 'signals/page-snapshots/snapshot-a/capture.png');
    $secondPath = OwnerFilesystem::path($second, 'signals/page-snapshots/snapshot-a/capture.png');

    expect($firstPath)->toStartWith('owners/')
        ->and($firstPath)->not->toBe($secondPath)
        ->and($firstPath)->toEndWith('/signals/page-snapshots/snapshot-a/capture.png');
});

it('validates PNG signatures, dimensions, byte limits, IEND and approved element bounds', function (): void {
    $valid = PageSnapshotValidator::assertPng(FakePageSnapshotRenderer::png(1440, 900), 100000);

    expect($valid['width'])->toBe(1440)
        ->and($valid['height'])->toBe(900)
        ->and($valid['checksum'])->toBe(hash('sha256', FakePageSnapshotRenderer::png(1440, 900)))
        ->and(PageSnapshotValidator::assertElementBounds(['hero' => ['x' => 10, 'y' => 20, 'width' => 100, 'height' => 50]], 1440, 900))
        ->toBe(['hero' => ['x' => 10, 'y' => 20, 'width' => 100, 'height' => 50]]);

    foreach ([
        'not-a-png',
        "\x89PNG\r\n\x1a\n" . 'truncated',
        mb_substr(FakePageSnapshotRenderer::png(1440, 900), 0, -4),
        mb_substr(FakePageSnapshotRenderer::png(1440, 900), 0, 30) . 'junk',
        FakePageSnapshotRenderer::png(16385, 900),
    ] as $invalid) {
        expect(fn () => PageSnapshotValidator::assertPng($invalid, 100000))->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => PageSnapshotValidator::assertPng(FakePageSnapshotRenderer::png(1440, 900), 10))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PageSnapshotValidator::assertElementBounds(['hero' => ['x' => 1400, 'y' => 0, 'width' => 100, 'height' => 50]], 1440, 900))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PageSnapshotValidator::assertElementBounds(['../hero' => ['x' => 0, 'y' => 0, 'width' => 10, 'height' => 10]], 1440, 900))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PageSnapshotValidator::assertElementBounds(['hero' => ['x' => '0', 'y' => 0, 'width' => 10, 'height' => 10]], 1440, 900))->toThrow(InvalidArgumentException::class);
});

it('accepts numeric element keys and preserves them through the snapshot descriptor and image flow', function (): void {
    $rect = ['x' => 10, 'y' => 20, 'width' => 100, 'height' => 50];
    $decoded = json_decode('{"123":{"x":10,"y":20,"width":100,"height":50},"hero":{"x":10,"y":20,"width":100,"height":50}}', true, 512, JSON_THROW_ON_ERROR);

    $validated = PageSnapshotValidator::assertElementBounds($decoded, 1440, 900);

    expect($validated)->toBe(['123' => $rect, 'hero' => $rect])
        ->and(array_map(static fn (int | string $key): string => (string) $key, array_keys($validated)))->toContain('123')
        ->and(json_decode((string) json_encode($validated), true, 512, JSON_THROW_ON_ERROR))->toBe($validated);

    foreach ([[-1 => $rect], [str_repeat('1', 65) => $rect], ['bad key' => $rect], ['' => $rect]] as $invalid) {
        expect(fn () => PageSnapshotValidator::assertElementBounds($invalid, 1440, 900))->toThrow(InvalidArgumentException::class);
    }

    $property = TrackedProperty::query()->create(['name' => 'Numeric Snapshot', 'slug' => 'numeric-snapshot-keys', 'currency' => 'MYR']);
    $contents = FakePageSnapshotRenderer::png(1440, 900);
    $storagePath = 'owners/test/signals/page-snapshots/' . Str::uuid() . '/image.png';
    $storage = new InMemoryPageSnapshotStorage;
    $storage->put('snapshots', $storagePath, $contents);
    app()->instance(PageSnapshotStorage::class, $storage);

    $now = CarbonImmutable::now();
    $snapshot = SignalPageSnapshot::query()->create([
        'tracked_property_id' => $property->id,
        'path' => '/',
        'page_version' => 'home-v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1440,
        'viewport_height' => 900,
        'document_width' => 1440,
        'document_height' => 900,
        'image_width' => 1440,
        'image_height' => 900,
        'element_bounds' => $validated,
        'status' => PageSnapshotStatus::Ready,
        'disk' => 'snapshots',
        'storage_path' => $storagePath,
        'checksum' => hash('sha256', $contents),
        'size_bytes' => mb_strlen($contents, '8bit'),
        'attempts' => 1,
        'requested_at' => $now,
        'started_at' => $now,
        'captured_at' => $now,
        'expires_at' => $now->addDays(30),
    ]);

    $read = app(PageSnapshotRead::class);
    $descriptor = $read->find((string) $snapshot->getKey());

    expect($descriptor)->not->toBeNull()
        ->and($descriptor->elementBounds['123'] ?? null)->toBe($rect)
        ->and($descriptor->elementBounds['hero'] ?? null)->toBe($rect)
        ->and(array_map(static fn (int | string $key): string => (string) $key, array_keys($descriptor->elementBounds)))->toContain('123')
        ->and($read->image((string) $snapshot->getKey()))->toBe($contents);
});
