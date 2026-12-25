<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerReference;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\CleanupReportExportArtifacts;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportExports;
use AIArmada\Signals\Features\Reporting\Actions\RequestReportExport;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use AIArmada\Signals\Features\Reporting\Queries\ReadReportExport;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;
use Tests\Support\EngineRace;

uses(SignalsEngineTestCase::class);

final class R3ArtSpyAdapter extends LocalFilesystemAdapter
{
    public static string $existsMode = 'ok';

    public static string $deleteMode = 'ok';

    public static string $listingMode = 'ok';

    public static int $listingCalls = 0;

    public static string $writeMode = 'ok';

    public static ?Closure $writeCallback = null;

    public static function reset(): void
    {
        self::$existsMode = 'ok';
        self::$deleteMode = 'ok';
        self::$listingMode = 'ok';
        self::$listingCalls = 0;
        self::$writeMode = 'ok';
        self::$writeCallback = null;
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        parent::writeStream($path, $contents, $config);

        if (self::$writeCallback !== null) {
            (self::$writeCallback)($path);
        }

        if (self::$writeMode === 'throws_after_write') {
            throw new RuntimeException('Injected storage write failure after bytes landed.');
        }
    }

    public function fileExists(string $path): bool
    {
        if (self::$existsMode === 'throws') {
            throw new RuntimeException('Injected storage exists failure.');
        }

        return parent::fileExists($path);
    }

    public function delete(string $path): void
    {
        if (self::$deleteMode === 'returns_false') {
            throw UnableToDeleteFile::atLocation($path);
        }

        if (self::$deleteMode === 'throws') {
            throw new RuntimeException('Injected storage delete failure.');
        }

        parent::delete($path);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        self::$listingCalls++;

        if (self::$listingMode === 'throws') {
            throw new RuntimeException('Injected storage listing failure.');
        }

        return parent::listContents($path, $deep);
    }
}

function r3ArtTables(): array
{
    return [(new SignalReportExportArtifact)->getTable(), (new SignalReportExport)->getTable()];
}

function r3ArtInstallSpy(): mixed
{
    $original = config('commerce-support.filesystem.disk');
    $defaultDisk = (string) config('filesystems.default');
    $root = (string) config('filesystems.disks.' . $defaultDisk . '.root');

    if ($root === '') {
        $root = storage_path('app/private');
    }

    Storage::extend('r3-art-spy', static function ($app, array $config): FilesystemAdapter {
        $config['throw'] = false;
        $adapter = new R3ArtSpyAdapter((string) $config['root']);

        return new FilesystemAdapter(new Filesystem($adapter), $adapter, $config);
    });
    config()->set('filesystems.disks.r3-art-spy', ['driver' => 'r3-art-spy', 'root' => $root, 'throw' => false]);
    config()->set('commerce-support.filesystem.disk', 'r3-art-spy');
    Storage::forgetDisk('r3-art-spy');
    R3ArtSpyAdapter::reset();

    return $original;
}

function r3ArtRemoveSpy(mixed $original): void
{
    config()->set('commerce-support.filesystem.disk', $original);
    Storage::forgetDisk('r3-art-spy');
    R3ArtSpyAdapter::reset();
}

function r3ArtSeedEvents(string $propertyId): void
{
    foreach (range(1, 3) as $index) {
        SignalEvent::query()->create([
            'tracked_property_id' => $propertyId,
            'consent_basis' => 'anonymous',
            'event_name' => 'custom.r3art',
            'event_category' => 'engagement',
            'occurred_at' => '2026-10-01T12:00:00Z',
            'path' => '/catalog/' . $index,
        ]);
    }
}

function r3ArtRequestExport(Model $requester, string $propertyId): string
{
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);

    return app(RequestReportExport::class)->run(
        new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $propertyId, eventNames: ['custom.r3art'], dimensions: ['path']),
        'json',
        $requester,
    );
}

function r3ArtPublish(Model $requester, string $propertyId): string
{
    r3ArtSeedEvents($propertyId);
    $exportId = r3ArtRequestExport($requester, $propertyId);
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);

    return $exportId;
}

function r3ArtArtifact(?string $ownerType, mixed $ownerId, string $exportId, string $token, ReportExportArtifactStatus $status, array $overrides = []): SignalReportExportArtifact
{
    $now = CarbonImmutable::now();

    $artifact = SignalReportExportArtifact::query()->create(array_merge([
        'owner_type' => $ownerType,
        'owner_id' => $ownerId === null ? null : (string) $ownerId,
        'export_id' => $exportId,
        'claim_token' => $token,
        'storage_path' => 'signals/exports/' . $exportId . '/' . $token . '.enc',
        'status' => $status,
        'lease_until' => null,
        'cleanup_available_at' => null,
        'retired_at' => in_array($status, [ReportExportArtifactStatus::CleanupPending, ReportExportArtifactStatus::CleanupProcessing], true) ? $now : null,
    ], $overrides));

    return $artifact;
}

function r3ArtFresh(string $artifactId): SignalReportExportArtifact
{
    return SignalReportExportArtifact::query()->withoutOwnerScope()->findOrFail($artifactId);
}

function r3ArtDrain(int $maxPasses = 30): void
{
    for ($pass = 0; $pass < $maxPasses; $pass++) {
        if (app(CleanupReportExportArtifacts::class)->run(500)['claimed'] === 0) {
            return;
        }
    }
}

function r3ArtRunUntilDeleted(string $artifactId, int $limit = 50, int $maxPasses = 25): void
{
    for ($pass = 0; $pass < $maxPasses; $pass++) {
        if (r3ArtFresh($artifactId)->status === ReportExportArtifactStatus::Deleted) {
            return;
        }

        app(CleanupReportExportArtifacts::class)->run($limit);
    }
}

function r3ArtMakeDue(string $artifactId): void
{
    [$table] = r3ArtTables();
    DB::table($table)->where('id', $artifactId)->update(['cleanup_available_at' => CarbonImmutable::now()->subSecond()]);
}

function r3ArtDownload(string $exportId, Model $requester): string
{
    $download = app(ReadReportExport::class)->download($exportId, $requester);
    ob_start();
    ($download['stream'])();

    return str_replace('\\/', '/', (string) ob_get_clean());
}

function r3ArtBackoffSeconds(SignalReportExportArtifact $artifact): int
{
    return (int) $artifact->cleanup_available_at->timestamp - CarbonImmutable::now()->timestamp;
}

it('recovers crash-before-write and crash-after-write generation leases through cleanup', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $now = CarbonImmutable::now();
    $noFileId = (string) Str::uuid7();
    $noFileToken = (string) Str::uuid7();
    $withFileId = (string) Str::uuid7();
    $withFileToken = (string) Str::uuid7();
    $missing = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $noFileId, $noFileToken, ReportExportArtifactStatus::Allocated, [
        'lease_until' => $now->subMinutes(2),
    ]);
    $written = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $withFileId, $withFileToken, ReportExportArtifactStatus::Allocated, [
        'lease_until' => $now->subMinutes(2),
    ]);
    $writtenPath = 'signals/exports/' . $withFileId . '/' . $withFileToken . '.enc';
    OwnerFilesystem::put($owner, $writtenPath, 'crashed-after-write');
    expect(OwnerFilesystem::exists($owner, $writtenPath))->toBeTrue();

    $recoveredGenerationLeases = 0;

    for ($pass = 0; $pass < 25; $pass++) {
        $recoveredGenerationLeases += app(CleanupReportExportArtifacts::class)->run(50)['recovered_generation_leases'];

        if (r3ArtFresh((string) $missing->id)->status === ReportExportArtifactStatus::Deleted
            && r3ArtFresh((string) $written->id)->status === ReportExportArtifactStatus::Deleted) {
            break;
        }
    }

    $missingFresh = r3ArtFresh((string) $missing->id);
    $writtenFresh = r3ArtFresh((string) $written->id);
    expect($recoveredGenerationLeases)->toBeGreaterThanOrEqual(2)
        ->and($missingFresh->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and($missingFresh->purged_at)->not->toBeNull()
        ->and($missingFresh->last_failure_code)->toBeNull()
        ->and($writtenFresh->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and($writtenFresh->purged_at)->not->toBeNull()
        ->and(OwnerFilesystem::exists($owner, $writtenPath))->toBeFalse();
});

it('publishes exactly one artifact matching the export storage path and serves the download', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 publish');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $exportId = r3ArtPublish($owner, (string) $property->id);

    $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
    $artifacts = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->get();

    expect($record->status)->toBe('ready')
        ->and($artifacts)->toHaveCount(1)
        ->and($artifacts->sole()->status)->toBe(ReportExportArtifactStatus::Published)
        ->and($artifacts->sole()->storage_path)->toBe($record->storage_path)
        ->and($artifacts->sole()->content_bytes)->toBeGreaterThan(0)
        ->and(r3ArtDownload($exportId, $owner))->toContain('/catalog/1');
});

it('fences an expired generation lease so a fresh attempt publishes and the stale file is cleaned', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 fence');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $exportId = r3ArtRequestExport($owner, (string) $property->id);
    $oldToken = (string) Str::uuid7();
    $now = CarbonImmutable::now();
    SignalReportExport::query()->forOwner()->whereKey($exportId)->update([
        'status' => 'processing', 'claim_token' => $oldToken,
        'lease_until' => $now->subMinutes(2), 'storage_path' => null, 'attempts' => 1,
    ]);
    $stale = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $oldToken, ReportExportArtifactStatus::Allocated, [
        'lease_until' => $now->subMinutes(2),
    ]);
    $stalePath = 'signals/exports/' . $exportId . '/' . $oldToken . '.enc';
    OwnerFilesystem::put($owner, $stalePath, 'stale-worker-bytes');

    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);

    $staleFresh = r3ArtFresh((string) $stale->id);
    $winner = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)
        ->where('status', ReportExportArtifactStatus::Published)->sole();
    expect($staleFresh->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and($staleFresh->cleanup_available_at)->not->toBeNull()
        ->and($staleFresh->cleanup_available_at->timestamp)->toBeLessThanOrEqual(CarbonImmutable::now()->timestamp + 2)
        ->and(SignalReportExport::query()->forOwner()->whereKey($exportId)->value('storage_path'))->toBe($winner->storage_path)
        ->and(r3ArtDownload($exportId, $owner))->toContain('/catalog/1');

    $latePublish = SignalReportExportArtifact::query()->forOwner()
        ->where('export_id', $exportId)->where('claim_token', $oldToken)
        ->where('status', ReportExportArtifactStatus::Allocated)
        ->update(['status' => ReportExportArtifactStatus::Published->value]);
    expect($latePublish)->toBe(0);

    r3ArtRunUntilDeleted((string) $stale->id);
    $staleAfter = r3ArtFresh((string) $stale->id);
    expect($staleAfter->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists($owner, $stalePath))->toBeFalse()
        ->and(r3ArtFresh((string) $winner->id)->status)->toBe(ReportExportArtifactStatus::Published)
        ->and(r3ArtDownload($exportId, $owner))->toContain('/catalog/2');
});

it('defers cleanup of a late stale writer until grace elapses then pulls cleanup forward on fenced publish', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 late writer');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $exportId = r3ArtRequestExport($owner, (string) $property->id);
    $token = (string) Str::uuid7();
    $leaseUntil = CarbonImmutable::now()->addSeconds(180);
    SignalReportExport::query()->forOwner()->whereKey($exportId)->update([
        'status' => 'processing', 'claim_token' => $token,
        'lease_until' => $leaseUntil, 'storage_path' => null, 'attempts' => 1,
    ]);
    $artifact = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $token, ReportExportArtifactStatus::Allocated, [
        'lease_until' => $leaseUntil,
    ]);
    $relative = 'signals/exports/' . $exportId . '/' . $token . '.enc';

    app(InvalidatePropertyExports::class)->invalidate((string) $property->id);

    $retired = r3ArtFresh((string) $artifact->id);
    expect(SignalReportExport::query()->forOwner()->whereKey($exportId)->exists())->toBeFalse()
        ->and($retired->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and($retired->cleanup_available_at->timestamp)->toBeGreaterThan(CarbonImmutable::now()->timestamp + 120);

    OwnerFilesystem::put($owner, $relative, 'late-writer-bytes');
    app(CleanupReportExportArtifacts::class)->run(50);

    $deferred = r3ArtFresh((string) $artifact->id);
    expect($deferred->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and(OwnerFilesystem::exists($owner, $relative))->toBeTrue();

    SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)
        ->update(['cleanup_available_at' => CarbonImmutable::now()]);
    r3ArtRunUntilDeleted((string) $artifact->id);

    expect(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists($owner, $relative))->toBeFalse();
});

it('revokes export access atomically on consent withdrawal then physically deletes via cleanup', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 consent');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    app(ManageSignalConsent::class)->grant((string) $property->id, 'r3-consent-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $exportId = r3ArtPublish($owner, (string) $property->id);
    $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
    $storagePath = (string) $record->storage_path;
    expect(r3ArtDownload($exportId, $owner))->toContain('/catalog/1');

    expect(app(ManageSignalConsent::class)->withdraw((string) $property->id, 'r3-consent-subject'))->toBeTrue();

    $artifact = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->sole();
    expect(SignalReportExport::query()->forOwner()->whereKey($exportId)->exists())->toBeFalse()
        ->and($artifact->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and($artifact->cleanup_available_at->timestamp)->toBeLessThanOrEqual(CarbonImmutable::now()->timestamp + 2)
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue()
        ->and(fn () => app(ReadReportExport::class)->download($exportId, $owner))->toThrow(ModelNotFoundException::class);

    r3ArtRunUntilDeleted((string) $artifact->id);

    expect(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeFalse();
});

it('keeps exports published and downloadable when withdrawal or invalidation rolls back', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 rollback');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    app(ManageSignalConsent::class)->grant((string) $property->id, 'r3-rollback-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $exportId = r3ArtPublish($owner, (string) $property->id);
    $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
    $storagePath = (string) $record->storage_path;

    expect(static fn () => DB::transaction(static function () use ($property): void {
        app(ManageSignalConsent::class)->withdraw((string) $property->id, 'r3-rollback-subject');

        throw new RuntimeException('rollback probe');
    }))->toThrow(RuntimeException::class, 'rollback probe');

    expect(SignalReportExport::query()->forOwner()->whereKey($exportId)->value('status'))->toBe('ready')
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->sole()->status)->toBe(ReportExportArtifactStatus::Published)
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue()
        ->and(r3ArtDownload($exportId, $owner))->toContain('/catalog/1');

    expect(static fn () => DB::transaction(static function () use ($property): void {
        app(InvalidatePropertyExports::class)->invalidate((string) $property->id);

        throw new RuntimeException('rollback probe');
    }))->toThrow(RuntimeException::class, 'rollback probe');

    expect(SignalReportExport::query()->forOwner()->whereKey($exportId)->value('status'))->toBe('ready')
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->sole()->status)->toBe(ReportExportArtifactStatus::Published)
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue()
        ->and(r3ArtDownload($exportId, $owner))->toContain('/catalog/3');
});

it('discovers retired artifacts after final export removal property deletion and owner deletion', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();

    $propertyA = $this->engineProperty('R3 final export');
    $exportA = r3ArtPublish($owner, (string) $propertyA->id);
    $pathA = (string) SignalReportExport::query()->forOwner()->findOrFail($exportA)->storage_path;
    $artifactA = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportA)->sole();
    app(InvalidatePropertyExports::class)->invalidate((string) $propertyA->id);
    expect(SignalReportExport::query()->forOwner()->where('tracked_property_id', $propertyA->id)->count())->toBe(0)
        ->and(SignalReportSchedule::query()->forOwner()->where('tracked_property_id', $propertyA->id)->count())->toBe(0);
    r3ArtRunUntilDeleted((string) $artifactA->id);
    expect(r3ArtFresh((string) $artifactA->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists($owner, $pathA))->toBeFalse();

    $propertyB = $this->engineProperty('R3 property gone');
    $exportB = r3ArtPublish($owner, (string) $propertyB->id);
    $pathB = (string) SignalReportExport::query()->forOwner()->findOrFail($exportB)->storage_path;
    $artifactB = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportB)->sole();
    $propertyB->delete();
    expect(TrackedProperty::query()->forOwner()->whereKey($propertyB->id)->exists())->toBeFalse()
        ->and(r3ArtFresh((string) $artifactB->id)->status)->toBe(ReportExportArtifactStatus::CleanupPending);
    r3ArtRunUntilDeleted((string) $artifactB->id);
    expect(r3ArtFresh((string) $artifactB->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists($owner, $pathB))->toBeFalse();

    $propertyC = $this->engineProperty('R3 owner gone');
    $exportC = r3ArtPublish($owner, (string) $propertyC->id);
    $recordC = SignalReportExport::query()->forOwner()->findOrFail($exportC);
    $pathC = (string) $recordC->storage_path;
    $artifactC = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportC)->sole();
    $ownerType = (string) $artifactC->owner_type;
    $ownerId = (string) $artifactC->owner_id;
    app(InvalidatePropertyExports::class)->invalidate((string) $propertyC->id);
    expect(OwnerReference::fromTypeAndId($ownerType, $ownerId)?->getKey())->toBe($ownerId)
        ->and(OwnerFilesystem::path(OwnerReference::fromTypeAndId($ownerType, $ownerId), $pathC))->toContain('owners/');
    DB::table('users')->where('id', $ownerId)->delete();
    expect(DB::table('users')->where('id', $ownerId)->exists())->toBeFalse()
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifactC->id)->exists())->toBeTrue();
    r3ArtRunUntilDeleted((string) $artifactC->id);
    $freshC = SignalReportExportArtifact::query()->withoutOwnerScope()->findOrFail($artifactC->id);
    expect($freshC->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists(OwnerReference::fromTypeAndId($ownerType, $ownerId), $pathC))->toBeFalse();
});

it('marks an already absent retired artifact deleted with a purge timestamp', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 already absent');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $exportId = r3ArtPublish($owner, (string) $property->id);
    $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
    $storagePath = (string) $record->storage_path;
    $artifact = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->sole();
    app(InvalidatePropertyExports::class)->invalidate((string) $property->id);
    expect(OwnerFilesystem::delete($owner, $storagePath))->toBeTrue();

    $alreadyAbsent = 0;

    for ($pass = 0; $pass < 25; $pass++) {
        $alreadyAbsent += app(CleanupReportExportArtifacts::class)->run(50)['already_absent'];

        if (r3ArtFresh((string) $artifact->id)->status === ReportExportArtifactStatus::Deleted) {
            break;
        }
    }

    $fresh = r3ArtFresh((string) $artifact->id);

    expect($alreadyAbsent)->toBeGreaterThanOrEqual(1)
        ->and($fresh->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and($fresh->purged_at)->not->toBeNull()
        ->and($fresh->last_failure_code)->toBeNull();
});

it('retries storage delete and exists failures with durable failure codes and backoff', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 storage failures');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $exportId = r3ArtPublish($owner, (string) $property->id);
    $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
    $storagePath = (string) $record->storage_path;
    $artifact = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->sole();
    app(InvalidatePropertyExports::class)->invalidate((string) $property->id);
    $originalDisk = r3ArtInstallSpy();

    try {
        R3ArtSpyAdapter::$deleteMode = 'returns_false';
        $resultA = app(CleanupReportExportArtifacts::class)->run(50);
        $freshA = r3ArtFresh((string) $artifact->id);
        expect($resultA['retry'])->toBeGreaterThanOrEqual(1)
            ->and($resultA['deleted'])->toBeGreaterThanOrEqual(0)
            ->and($freshA->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($freshA->cleanup_attempts)->toBe(1)
            ->and($freshA->last_failure_code)->toBe('storage_delete_failed')
            ->and($freshA->cleanup_available_at->isFuture())->toBeTrue()
            ->and(r3ArtBackoffSeconds($freshA))->toBeGreaterThanOrEqual(25)
            ->and(r3ArtBackoffSeconds($freshA))->toBeLessThanOrEqual(35)
            ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();

        r3ArtMakeDue((string) $artifact->id);
        R3ArtSpyAdapter::$deleteMode = 'throws';
        $resultB = app(CleanupReportExportArtifacts::class)->run(50);
        $freshB = r3ArtFresh((string) $artifact->id);
        expect($resultB['retry'])->toBeGreaterThanOrEqual(1)
            ->and($freshB->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($freshB->cleanup_attempts)->toBe(2)
            ->and($freshB->last_failure_code)->toBe('storage_delete_failed')
            ->and(r3ArtBackoffSeconds($freshB))->toBeGreaterThanOrEqual(55)
            ->and(r3ArtBackoffSeconds($freshB))->toBeLessThanOrEqual(65);

        r3ArtMakeDue((string) $artifact->id);
        R3ArtSpyAdapter::$deleteMode = 'ok';
        R3ArtSpyAdapter::$existsMode = 'throws';
        $resultC = app(CleanupReportExportArtifacts::class)->run(50);
        $freshC = r3ArtFresh((string) $artifact->id);
        expect($resultC['retry'])->toBeGreaterThanOrEqual(1)
            ->and($freshC->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($freshC->cleanup_attempts)->toBe(3)
            ->and($freshC->last_failure_code)->toBe('storage_exists_failed')
            ->and($freshC->purged_at)->toBeNull()
            ->and(r3ArtBackoffSeconds($freshC))->toBeGreaterThanOrEqual(115)
            ->and(r3ArtBackoffSeconds($freshC))->toBeLessThanOrEqual(125);

        R3ArtSpyAdapter::$existsMode = 'ok';
        r3ArtMakeDue((string) $artifact->id);
        r3ArtRunUntilDeleted((string) $artifact->id);
        $freshD = r3ArtFresh((string) $artifact->id);
        expect($freshD->status)->toBe(ReportExportArtifactStatus::Deleted)
            ->and($freshD->last_failure_code)->toBeNull()
            ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeFalse();
    } finally {
        r3ArtRemoveSpy($originalDisk);
    }
});

it('recovers an expired cleanup lease and fences stale cleanup acknowledgements', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $now = CarbonImmutable::now();

    $crashExport = (string) Str::uuid7();
    $crashToken = (string) Str::uuid7();
    $crashed = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $crashExport, $crashToken, ReportExportArtifactStatus::CleanupProcessing, [
        'cleanup_token' => (string) Str::uuid7(),
        'cleanup_attempts' => 1,
        'lease_until' => $now->subMinutes(5),
        'cleanup_available_at' => $now->subMinutes(5),
    ]);
    $crashedPath = 'signals/exports/' . $crashExport . '/' . $crashToken . '.enc';
    OwnerFilesystem::put($owner, $crashedPath, 'crashed-cleaner');

    $fenceExport = (string) Str::uuid7();
    $fenceToken = (string) Str::uuid7();
    $staleToken = (string) Str::uuid7();
    $winningToken = (string) Str::uuid7();
    $fenced = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $fenceExport, $fenceToken, ReportExportArtifactStatus::CleanupProcessing, [
        'cleanup_token' => $staleToken,
        'cleanup_attempts' => 1,
        'lease_until' => $now->addMinutes(5),
    ]);
    $fencedPath = 'signals/exports/' . $fenceExport . '/' . $fenceToken . '.enc';
    OwnerFilesystem::put($owner, $fencedPath, 'fenced-cleaner');
    SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($fenced->id)->update([
        'cleanup_token' => $winningToken,
        'lease_until' => CarbonImmutable::now()->addMinutes(5),
    ]);

    $staleAck = SignalReportExportArtifact::query()->withoutOwnerScope()
        ->whereKey($fenced->id)
        ->where('status', ReportExportArtifactStatus::CleanupProcessing)
        ->where('cleanup_token', $staleToken)
        ->where('lease_until', '>', CarbonImmutable::now())
        ->update(['status' => ReportExportArtifactStatus::Deleted->value, 'purged_at' => CarbonImmutable::now()]);
    $fencedFresh = r3ArtFresh((string) $fenced->id);
    expect($staleAck)->toBe(0)
        ->and($fencedFresh->status)->toBe(ReportExportArtifactStatus::CleanupProcessing)
        ->and($fencedFresh->cleanup_token)->toBe($winningToken);

    $recoveredCleanupLeases = 0;

    for ($pass = 0; $pass < 25; $pass++) {
        $recoveredCleanupLeases += app(CleanupReportExportArtifacts::class)->run(50)['recovered_cleanup_leases'];

        if (r3ArtFresh((string) $crashed->id)->status === ReportExportArtifactStatus::Deleted) {
            break;
        }
    }

    $crashedFresh = r3ArtFresh((string) $crashed->id);
    expect($recoveredCleanupLeases)->toBeGreaterThanOrEqual(1)
        ->and($crashedFresh->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and($crashedFresh->last_failure_code)->toBeNull()
        ->and($crashedFresh->purged_at)->not->toBeNull()
        ->and(OwnerFilesystem::exists($owner, $crashedPath))->toBeFalse()
        ->and(r3ArtFresh((string) $fenced->id)->status)->toBe(ReportExportArtifactStatus::CleanupProcessing);

    SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($fenced->id)
        ->update(['lease_until' => CarbonImmutable::now()->subMinute()]);
    r3ArtRunUntilDeleted((string) $fenced->id);
    expect(r3ArtFresh((string) $fenced->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists($owner, $fencedPath))->toBeFalse();
});

it('claims disjoint cleanup batches across two concurrent cleanup workers', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $ids = [];
    $paths = [];

    foreach (range(1, 20) as $index) {
        $exportId = (string) Str::uuid7();
        $token = (string) Str::uuid7();
        $artifact = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $token, ReportExportArtifactStatus::CleanupPending, [
            'cleanup_available_at' => CarbonImmutable::now()->subSecond(),
            'content_bytes' => 17,
        ]);
        $ids[] = (string) $artifact->id;
        $paths[] = 'signals/exports/' . $exportId . '/' . $token . '.enc';
    }

    foreach ($paths as $path) {
        OwnerFilesystem::put($owner, $path, 'concurrent-cleanup');
    }

    $worker = static function (): array {
        $passes = [];

        for ($pass = 0; $pass < 6; $pass++) {
            $result = app(CleanupReportExportArtifacts::class)->run(10);
            $passes[] = ['claimed' => $result['claimed'], 'deleted' => $result['deleted']];

            if ($result['claimed'] === 0) {
                break;
            }
        }

        return $passes;
    };

    $results = EngineRace::run([
        'alpha' => $worker,
        'beta' => $worker,
    ]);

    $deletedOurs = 0;
    $purgedOurs = 0;

    foreach ($ids as $id) {
        $fresh = r3ArtFresh($id);
        $deletedOurs += $fresh->status === ReportExportArtifactStatus::Deleted ? 1 : 0;
        $purgedOurs += $fresh->purged_at !== null ? 1 : 0;
    }

    $totalClaimed = 0;
    $totalDeleted = 0;

    foreach ($results as $passes) {
        foreach ($passes as $pass) {
            expect($pass['claimed'])->toBeLessThanOrEqual(10)
                ->and($pass['deleted'])->toBeLessThanOrEqual($pass['claimed']);
            $totalClaimed += $pass['claimed'];
            $totalDeleted += $pass['deleted'];
        }
    }

    expect($deletedOurs)->toBe(20)
        ->and($purgedOurs)->toBe(20)
        ->and($totalDeleted)->toBeGreaterThanOrEqual(20)
        ->and(array_filter($paths, static fn (string $path): bool => OwnerFilesystem::exists($owner, $path)))->toBeEmpty();
});

it('never claims a published artifact or an actively leased allocated artifact during concurrent cleanup', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 publisher race');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $exportId = r3ArtPublish($owner, (string) $property->id);
    $published = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->sole();
    $publishedPath = (string) $published->storage_path;

    $activeExport = (string) Str::uuid7();
    $activeToken = (string) Str::uuid7();
    $active = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $activeExport, $activeToken, ReportExportArtifactStatus::Allocated, [
        'lease_until' => CarbonImmutable::now()->addMinutes(5),
    ]);
    $activePath = 'signals/exports/' . $activeExport . '/' . $activeToken . '.enc';
    OwnerFilesystem::put($owner, $activePath, 'active-writer');

    $results = EngineRace::run([
        'publisher' => static function (string $dir) use ($exportId): bool {
            return DB::transaction(static function () use ($dir, $exportId): bool {
                SignalReportExport::query()->forOwner()->whereKey($exportId)->lockForUpdate()->firstOrFail(['id']);
                file_put_contents($dir . '/publisher-locked', '1');
                EngineRace::awaitMarker($dir . '/sweeper-done');

                return true;
            });
        },
        'sweeper' => static function (string $dir) use ($owner, $publishedPath, $activePath): array {
            EngineRace::awaitMarker($dir . '/publisher-locked');
            app(CleanupReportExportArtifacts::class)->run(50);
            app(CleanupReportExportArtifacts::class)->run(50);
            file_put_contents($dir . '/sweeper-done', '1');

            return [
                'published' => OwnerFilesystem::exists($owner, $publishedPath),
                'active' => OwnerFilesystem::exists($owner, $activePath),
            ];
        },
    ]);

    expect($results['publisher'])->toBeTrue()
        ->and($results['sweeper']['published'])->toBeTrue()
        ->and($results['sweeper']['active'])->toBeTrue()
        ->and(r3ArtFresh((string) $published->id)->status)->toBe(ReportExportArtifactStatus::Published)
        ->and(r3ArtFresh((string) $active->id)->status)->toBe(ReportExportArtifactStatus::Allocated)
        ->and(r3ArtDownload($exportId, $owner))->toContain('/catalog/2');
});

it('performs zero filesystem listing operations across publish invalidate and cleanup', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 no listing');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $exportId = r3ArtRequestExport($owner, (string) $property->id);
    $originalDisk = r3ArtInstallSpy();

    try {
        R3ArtSpyAdapter::$listingMode = 'throws';
        expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);
        $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
        $storagePath = (string) $record->storage_path;
        $artifact = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->sole();
        expect(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();

        app(InvalidatePropertyExports::class)->invalidate((string) $property->id);
        r3ArtRunUntilDeleted((string) $artifact->id);

        expect(R3ArtSpyAdapter::$listingCalls)->toBe(0)
            ->and(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
            ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeFalse();
    } finally {
        r3ArtRemoveSpy($originalDisk);
    }

    expect(R3ArtSpyAdapter::$listingCalls)->toBe(0);
});

it('isolates cross-tenant cleanup and fails closed on a malformed storage path', function (): void {
    $this->useEngine();
    $ownerA = $this->engineOwner;
    expect($ownerA)->not->toBeNull();
    $ownerB = User::query()->create([
        'name' => 'Engine Owner B',
        'email' => 'sigeng-b-' . Str::lower(Str::random(12)) . '@example.com',
        'password' => 'secret',
    ]);
    $now = CarbonImmutable::now();
    $exportA = (string) Str::uuid7();
    $tokenA = (string) Str::uuid7();
    $artifactA = r3ArtArtifact($ownerA->getMorphClass(), $ownerA->getKey(), $exportA, $tokenA, ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->subSecond(), 'content_bytes' => 11,
    ]);
    $pathA = 'signals/exports/' . $exportA . '/' . $tokenA . '.enc';
    OwnerFilesystem::put($ownerA, $pathA, 'owner-a-retired');

    $exportB = (string) Str::uuid7();
    $tokenB = (string) Str::uuid7();
    $pathB = 'signals/exports/' . $exportB . '/' . $tokenB . '.enc';
    $exportBPub = (string) Str::uuid7();
    $tokenBPub = (string) Str::uuid7();
    $pathBPub = 'signals/exports/' . $exportBPub . '/' . $tokenBPub . '.enc';
    [$artifactB, $artifactBPub] = OwnerContext::withOwner($ownerB, static function () use ($ownerB, $exportB, $tokenB, $exportBPub, $tokenBPub, $now): array {
        $retired = r3ArtArtifact($ownerB->getMorphClass(), $ownerB->getKey(), $exportB, $tokenB, ReportExportArtifactStatus::CleanupPending, [
            'cleanup_available_at' => $now->subSecond(), 'content_bytes' => 13,
        ]);
        $published = r3ArtArtifact($ownerB->getMorphClass(), $ownerB->getKey(), $exportBPub, $tokenBPub, ReportExportArtifactStatus::Published, [
            'content_bytes' => 19,
        ]);

        return [$retired, $published];
    });
    OwnerFilesystem::put($ownerB, $pathB, 'owner-b-retired');
    OwnerFilesystem::put($ownerB, $pathBPub, 'owner-b-published');

    expect(OwnerFilesystem::path($ownerA, $pathA))->not->toBe(OwnerFilesystem::path($ownerB, $pathA));

    $exportBad = (string) Str::uuid7();
    $tokenBad = (string) Str::uuid7();
    $artifactBad = r3ArtArtifact($ownerA->getMorphClass(), $ownerA->getKey(), $exportBad, $tokenBad, ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->subSecond(),
        'storage_path' => '../escape.enc',
    ]);
    OwnerFilesystem::put($ownerA, 'escape.enc', 'keep-me');

    r3ArtRunUntilDeleted((string) $artifactA->id);
    r3ArtRunUntilDeleted((string) $artifactB->id);

    for ($pass = 0; $pass < 50; $pass++) {
        if (r3ArtFresh((string) $artifactBad->id)->last_failure_code === 'invalid_storage_path') {
            break;
        }

        app(CleanupReportExportArtifacts::class)->run(50);
    }

    $badFresh = r3ArtFresh((string) $artifactBad->id);
    expect(r3ArtFresh((string) $artifactA->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists($ownerA, $pathA))->toBeFalse()
        ->and(r3ArtFresh((string) $artifactB->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists($ownerB, $pathB))->toBeFalse()
        ->and(r3ArtFresh((string) $artifactBPub->id)->status)->toBe(ReportExportArtifactStatus::Published)
        ->and(OwnerFilesystem::exists($ownerB, $pathBPub))->toBeTrue()
        ->and($badFresh->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and($badFresh->last_failure_code)->toBe('invalid_storage_path')
        ->and(OwnerFilesystem::exists($ownerA, 'escape.enc'))->toBeTrue();
});

it('allocates publishes retires and cleans a global artifact at the exact global path', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();

    $published = OwnerContext::withOwner(null, function () use ($owner): array {
        $property = $this->engineProperty('R3 global');
        r3ArtSeedEvents((string) $property->id);
        $exportId = r3ArtRequestExport($owner, (string) $property->id);
        expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);
        $record = SignalReportExport::query()->withoutOwnerScope()->findOrFail($exportId);
        $artifact = SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $exportId)->sole();

        return [
            'property' => (string) $property->id,
            'export' => $exportId,
            'path' => (string) $record->storage_path,
            'artifact' => (string) $artifact->id,
            'owner_type' => $artifact->owner_type,
            'owner_id' => $artifact->owner_id,
        ];
    });

    expect($published['owner_type'])->toBeNull()
        ->and($published['owner_id'])->toBeNull()
        ->and(OwnerReference::fromTypeAndId(null, null))->toBeNull()
        ->and(OwnerFilesystem::path(null, $published['path']))->toBe('owners/global/' . $published['path'])
        ->and(OwnerFilesystem::exists(null, $published['path']))->toBeTrue()
        ->and(r3ArtFresh($published['artifact'])->status)->toBe(ReportExportArtifactStatus::Published);

    OwnerContext::withOwner(null, function () use ($published): void {
        app(InvalidatePropertyExports::class)->invalidate($published['property']);
    });

    expect(r3ArtFresh($published['artifact'])->status)->toBe(ReportExportArtifactStatus::CleanupPending);

    r3ArtRunUntilDeleted($published['artifact']);

    expect(r3ArtFresh($published['artifact'])->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists(null, $published['path']))->toBeFalse();
});

it('keeps repeated deletion failures durable with exponential backoff capped at 3600 seconds', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 backoff cap');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $exportId = r3ArtPublish($owner, (string) $property->id);
    $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
    $storagePath = (string) $record->storage_path;
    $artifact = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->sole();
    app(InvalidatePropertyExports::class)->invalidate((string) $property->id);
    $originalDisk = r3ArtInstallSpy();

    try {
        R3ArtSpyAdapter::$deleteMode = 'throws';
        $expectedBackoffs = [30, 60, 120, 240, 480, 960, 1920, 3600, 3600, 3600];

        foreach ($expectedBackoffs as $index => $expected) {
            r3ArtMakeDue((string) $artifact->id);
            app(CleanupReportExportArtifacts::class)->run(50);
            $fresh = r3ArtFresh((string) $artifact->id);
            $backoff = r3ArtBackoffSeconds($fresh);
            expect($fresh->status)->toBe(ReportExportArtifactStatus::CleanupPending)
                ->and($fresh->cleanup_attempts)->toBe($index + 1)
                ->and($fresh->last_failure_code)->toBe('storage_delete_failed')
                ->and($fresh->purged_at)->toBeNull()
                ->and($backoff)->toBeGreaterThanOrEqual($expected - 6)
                ->and($backoff)->toBeLessThanOrEqual($expected + 6);
        }

        expect(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();
    } finally {
        r3ArtRemoveSpy($originalDisk);
    }

    r3ArtMakeDue((string) $artifact->id);
    r3ArtRunUntilDeleted((string) $artifact->id);
    expect(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeFalse();
});

it('is idempotent reports accurate health prunes tombstones and serves console metrics', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R3 health');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $exportId = r3ArtPublish($owner, (string) $property->id);
    $artifact = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->sole();
    app(InvalidatePropertyExports::class)->invalidate((string) $property->id);
    r3ArtRunUntilDeleted((string) $artifact->id);
    $deleted = r3ArtFresh((string) $artifact->id);
    expect($deleted->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and($deleted->purged_at)->not->toBeNull();
    $purgedAt = $deleted->purged_at->toIso8601String();

    app(CleanupReportExportArtifacts::class)->run(50);
    $again = r3ArtFresh((string) $artifact->id);
    expect($again->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and($again->purged_at->toIso8601String())->toBe($purgedAt);

    $cleanup = app(CleanupReportExportArtifacts::class);
    $before = $cleanup->health();
    $now = CarbonImmutable::now();
    $probeExportA = (string) Str::uuid7();
    $probeA = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $probeExportA, (string) Str::uuid7(), ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->addHour(), 'content_bytes' => 100,
    ]);
    $probeExportB = (string) Str::uuid7();
    $probeB = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $probeExportB, (string) Str::uuid7(), ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->addHour(), 'content_bytes' => 250,
    ]);
    SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($probeB->id)
        ->update(['created_at' => $now->subSeconds(3600), 'retired_at' => $now->subSeconds(3600)]);
    $probeExportC = (string) Str::uuid7();
    $probeC = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $probeExportC, (string) Str::uuid7(), ReportExportArtifactStatus::Allocated, [
        'lease_until' => $now->subMinute(),
    ]);
    $probeExportD = (string) Str::uuid7();
    $probeD = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $probeExportD, (string) Str::uuid7(), ReportExportArtifactStatus::CleanupProcessing, [
        'lease_until' => $now->subMinute(), 'cleanup_token' => (string) Str::uuid7(), 'content_bytes' => 40,
    ]);
    $after = $cleanup->health();

    expect($after['pending_cleanup'] - $before['pending_cleanup'])->toBeGreaterThanOrEqual(2)
        ->and($after['retired_bytes'] - $before['retired_bytes'])->toBeGreaterThanOrEqual(390)
        ->and($after['expired_generation_leases'] - $before['expired_generation_leases'])->toBeGreaterThanOrEqual(1)
        ->and($after['expired_cleanup_leases'] - $before['expired_cleanup_leases'])->toBeGreaterThanOrEqual(1)
        ->and($after['oldest_pending_age_seconds'])->toBeGreaterThanOrEqual(3590);

    $healthExit = Artisan::call('signals:cleanup-report-export-artifacts', ['--health' => true]);
    $healthOutput = json_decode(Artisan::output(), true);
    expect($healthExit)->toBe(0)
        ->and($healthOutput)->toBeArray()
        ->and(array_keys($healthOutput))->toContain('pending_cleanup')
        ->and(array_keys($healthOutput))->toContain('oldest_pending_age_seconds')
        ->and(array_keys($healthOutput))->toContain('expired_generation_leases')
        ->and(array_keys($healthOutput))->toContain('expired_cleanup_leases')
        ->and(array_keys($healthOutput))->toContain('retired_bytes');

    $runExit = Artisan::call('signals:cleanup-report-export-artifacts', ['--limit' => 25]);
    $runOutput = json_decode(Artisan::output(), true);
    expect($runExit)->toBe(0)
        ->and($runOutput)->toBeArray()
        ->and(array_keys($runOutput))->toContain('claimed')
        ->and(array_keys($runOutput))->toContain('deleted')
        ->and(array_keys($runOutput))->toContain('already_absent')
        ->and(array_keys($runOutput))->toContain('pruned_tombstones')
        ->and(array_keys($runOutput))->toContain('duration_ms');

    $oldExport = (string) Str::uuid7();
    $oldTombstone = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $oldExport, (string) Str::uuid7(), ReportExportArtifactStatus::Deleted, [
        'purged_at' => $now->subHours(48),
    ]);
    $newExport = (string) Str::uuid7();
    $recentTombstone = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $newExport, (string) Str::uuid7(), ReportExportArtifactStatus::Deleted, [
        'purged_at' => $now,
    ]);

    $pruneResult = (new CleanupReportExportArtifacts(tombstoneRetentionHours: 24))->run(50);

    expect($pruneResult['pruned_tombstones'])->toBeGreaterThanOrEqual(1)
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($oldTombstone->id)->exists())->toBeFalse()
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($recentTombstone->id)->exists())->toBeTrue();

    [$artifactTable] = r3ArtTables();
    DB::table($artifactTable)->whereIn('id', [
        (string) $probeA->id, (string) $probeB->id, (string) $probeC->id, (string) $probeD->id, (string) $recentTombstone->id,
    ])->delete();
});

it('writes downloads and cleans exports under the record owner when owner scoping is disabled', function (): void {
    $this->useEngine();
    $tenantA = $this->engineOwner;
    expect($tenantA)->not->toBeNull();
    $tenantB = User::query()->create([
        'name' => 'Engine Owner B',
        'email' => 'sigeng-b-' . Str::lower(Str::random(12)) . '@example.com',
        'password' => 'secret',
    ]);
    config()->set('signals.owner.enabled', false);

    $property = $this->engineProperty('R3 owner disabled');
    r3ArtSeedEvents((string) $property->id);
    $exportId = r3ArtRequestExport($tenantA, (string) $property->id);

    for ($pass = 0; $pass < 20; $pass++) {
        app(ProcessReportExports::class)->run();

        if (SignalReportExport::query()->withoutOwnerScope()->whereKey($exportId)->value('status') === 'ready') {
            break;
        }
    }

    expect(SignalReportExport::query()->withoutOwnerScope()->whereKey($exportId)->value('status'))->toBe('ready');

    $record = SignalReportExport::query()->withoutOwnerScope()->findOrFail($exportId);
    $artifact = SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $exportId)->sole();
    $storagePath = (string) $record->storage_path;

    expect($record->owner_type)->toBeNull()
        ->and($record->owner_id)->toBeNull()
        ->and($artifact->owner_type)->toBeNull()
        ->and($artifact->owner_id)->toBeNull()
        ->and(OwnerFilesystem::path(null, $storagePath))->toBe('owners/global/' . $storagePath)
        ->and(OwnerFilesystem::exists(null, $storagePath))->toBeTrue()
        ->and(OwnerFilesystem::exists($tenantA, $storagePath))->toBeFalse();

    $downloaded = OwnerContext::withOwner($tenantB, fn (): string => r3ArtDownload($exportId, $tenantA));

    expect($downloaded)->toContain('/catalog/1');

    app(InvalidatePropertyExports::class)->invalidate((string) $property->id);

    expect(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::CleanupPending);

    $deletedCount = 0;

    for ($pass = 0; $pass < 25; $pass++) {
        $deletedCount += app(CleanupReportExportArtifacts::class)->run(50)['deleted'];

        if (r3ArtFresh((string) $artifact->id)->status === ReportExportArtifactStatus::Deleted) {
            break;
        }
    }

    expect($deletedCount)->toBeGreaterThanOrEqual(1)
        ->and(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists(null, $storagePath))->toBeFalse()
        ->and(OwnerFilesystem::exists($tenantA, $storagePath))->toBeFalse()
        ->and(OwnerFilesystem::exists($tenantB, $storagePath))->toBeFalse();
});

it('leaves a deleted artifact deleted when an ultra-late stale writer is fenced before writing', function (): void {
    $this->useEngine();
    r3ArtDrain();
    $property = $this->engineProperty('R3 ultra late');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $exportId = r3ArtRequestExport($owner, (string) $property->id);
    $real = app(AnalyticsRead::class);
    $fake = new class($real, $exportId) implements AnalyticsRead
    {
        public ?string $token = null;

        public function __construct(private AnalyticsRead $real, private string $exportId) {}

        public function query(AnalyticsQuery $specification): array
        {
            return $this->real->query($specification);
        }

        public function queryForExport(AnalyticsQuery $specification): array
        {
            $this->token = (string) SignalReportExport::query()->withoutOwnerScope()->whereKey($this->exportId)->value('claim_token');
            SignalReportExport::query()->withoutOwnerScope()->whereKey($this->exportId)->update(['lease_until' => CarbonImmutable::now()->subMinute()]);
            SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $this->exportId)->where('claim_token', $this->token)
                ->update(['status' => ReportExportArtifactStatus::Deleted->value, 'purged_at' => CarbonImmutable::now(), 'cleanup_token' => (string) Str::uuid7()]);

            return $this->real->queryForExport($specification);
        }
    };
    app()->instance(AnalyticsRead::class, $fake);

    $counts = app(ProcessReportExports::class)->run(1);

    expect($counts['ready'])->toBe(0)
        ->and($fake->token)->not->toBeNull();

    $relative = 'signals/exports/' . $exportId . '/' . $fake->token . '.enc';
    $artifact = SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $exportId)->where('claim_token', $fake->token)->sole();

    expect($artifact->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and($artifact->purged_at)->not->toBeNull()
        ->and($artifact->write_started_at)->toBeNull()
        ->and($artifact->writer_terminated_at)->not->toBeNull()
        ->and($artifact->content_bytes)->toBeNull()
        ->and(OwnerFilesystem::exists($owner, $relative))->toBeFalse();

    app(CleanupReportExportArtifacts::class)->run(50);

    expect(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(r3ArtFresh((string) $artifact->id)->writer_terminated_at)->not->toBeNull()
        ->and(OwnerFilesystem::exists($owner, $relative))->toBeFalse();
});

it('does not resurrect a pruned artifact when a stale writer is fenced before writing', function (): void {
    $this->useEngine();
    r3ArtDrain();
    $property = $this->engineProperty('R3 ultra late pruned');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $exportId = r3ArtRequestExport($owner, (string) $property->id);
    $real = app(AnalyticsRead::class);
    $fake = new class($real, $exportId) implements AnalyticsRead
    {
        public ?string $token = null;

        public function __construct(private AnalyticsRead $real, private string $exportId) {}

        public function query(AnalyticsQuery $specification): array
        {
            return $this->real->query($specification);
        }

        public function queryForExport(AnalyticsQuery $specification): array
        {
            $this->token = (string) SignalReportExport::query()->withoutOwnerScope()->whereKey($this->exportId)->value('claim_token');
            SignalReportExport::query()->withoutOwnerScope()->whereKey($this->exportId)->update(['lease_until' => CarbonImmutable::now()->subMinute()]);
            SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $this->exportId)->where('claim_token', $this->token)->delete();

            return $this->real->queryForExport($specification);
        }
    };
    app()->instance(AnalyticsRead::class, $fake);

    $counts = app(ProcessReportExports::class)->run(1);

    expect($counts['ready'])->toBe(0)
        ->and($fake->token)->not->toBeNull();

    $relative = 'signals/exports/' . $exportId . '/' . $fake->token . '.enc';

    expect(SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $exportId)->where('claim_token', $fake->token)->exists())->toBeFalse()
        ->and(OwnerFilesystem::exists($owner, $relative))->toBeFalse();

    app(CleanupReportExportArtifacts::class)->run(50);

    expect(SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $exportId)->where('claim_token', $fake->token)->exists())->toBeFalse()
        ->and(OwnerFilesystem::exists($owner, $relative))->toBeFalse();
});

it('fails closed on cleanup inside an active transaction and a raw PDO transaction', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $now = CarbonImmutable::now();
    $exportId = (string) Str::uuid7();
    $token = (string) Str::uuid7();
    $artifact = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $token, ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->subSecond(),
    ]);
    $relative = 'signals/exports/' . $exportId . '/' . $token . '.enc';
    OwnerFilesystem::put($owner, $relative, 'fail-closed');

    $transactionResult = null;
    DB::transaction(static function () use (&$transactionResult): void {
        $transactionResult = app(CleanupReportExportArtifacts::class)->run(50);
    });

    expect($transactionResult['claimed'])->toBe(0)
        ->and($transactionResult['deleted'])->toBe(0)
        ->and($transactionResult['duration_ms'])->toBe(0)
        ->and(OwnerFilesystem::exists($owner, $relative))->toBeTrue()
        ->and(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::CleanupPending);

    $pdo = DB::connection()->getPdo();
    $pdo->beginTransaction();
    $pdoResult = null;

    try {
        $pdoResult = app(CleanupReportExportArtifacts::class)->run(50);
    } finally {
        $pdo->rollBack();
    }

    expect($pdoResult['claimed'])->toBe(0)
        ->and($pdoResult['deleted'])->toBe(0)
        ->and(OwnerFilesystem::exists($owner, $relative))->toBeTrue()
        ->and(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::CleanupPending);

    $deletedCount = 0;

    for ($pass = 0; $pass < 25; $pass++) {
        $deletedCount += app(CleanupReportExportArtifacts::class)->run(50)['deleted'];

        if (r3ArtFresh((string) $artifact->id)->status === ReportExportArtifactStatus::Deleted) {
            break;
        }
    }

    expect($deletedCount)->toBeGreaterThanOrEqual(1)
        ->and(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and(OwnerFilesystem::exists($owner, $relative))->toBeFalse();
});

it('preserves ready and actively leased exports during generation lease recovery', function (): void {
    $this->useEngine();
    r3ArtDrain();
    $property = $this->engineProperty('R3 recovery guard');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $exportId = r3ArtPublish($owner, (string) $property->id);
    $published = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->sole();
    $publishedPath = (string) $published->storage_path;
    SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($published->id)
        ->update(['status' => ReportExportArtifactStatus::Allocated->value, 'lease_until' => CarbonImmutable::now()->subMinutes(2)]);

    $activeExportId = r3ArtRequestExport($owner, (string) $property->id);
    $activeToken = (string) Str::uuid7();
    SignalReportExport::query()->forOwner()->whereKey($activeExportId)->update([
        'status' => 'processing', 'claim_token' => $activeToken,
        'lease_until' => CarbonImmutable::now()->addMinutes(5), 'attempts' => 1,
    ]);
    $active = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $activeExportId, $activeToken, ReportExportArtifactStatus::Allocated, [
        'lease_until' => CarbonImmutable::now()->subMinutes(2),
    ]);
    $activePath = 'signals/exports/' . $activeExportId . '/' . $activeToken . '.enc';
    OwnerFilesystem::put($owner, $activePath, 'active-writer');

    r3ArtDrain();

    $result = app(CleanupReportExportArtifacts::class)->run(50);

    expect($result['recovered_generation_leases'])->toBe(0)
        ->and(r3ArtFresh((string) $published->id)->status)->toBe(ReportExportArtifactStatus::Allocated)
        ->and(r3ArtFresh((string) $active->id)->status)->toBe(ReportExportArtifactStatus::Allocated)
        ->and(OwnerFilesystem::exists($owner, $publishedPath))->toBeTrue()
        ->and(OwnerFilesystem::exists($owner, $activePath))->toBeTrue()
        ->and(SignalReportExport::query()->forOwner()->whereKey($exportId)->value('status'))->toBe('ready');

    SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($published->id)
        ->update(['status' => ReportExportArtifactStatus::Published->value, 'lease_until' => null]);

    expect(r3ArtDownload($exportId, $owner))->toContain('/catalog/1');

    [$artifactTable] = r3ArtTables();
    DB::table($artifactTable)->whereIn('id', [(string) $published->id, (string) $active->id])->delete();
    SignalReportExport::query()->withoutOwnerScope()->whereKey($activeExportId)->delete();
});

it('measures health pending age from retirement instead of creation', function (): void {
    $this->useEngine();
    r3ArtDrain();
    [$pendingTable] = r3ArtTables();
    DB::table($pendingTable)->where('status', ReportExportArtifactStatus::CleanupPending->value)->delete();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $now = CarbonImmutable::now();
    $probe = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), (string) Str::uuid7(), (string) Str::uuid7(), ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->addHour(),
        'content_bytes' => 10,
    ]);
    [$artifactTable] = r3ArtTables();
    DB::table($artifactTable)->where('id', $probe->id)->update([
        'created_at' => $now->subDay(),
        'retired_at' => $now->subSeconds(2),
    ]);

    try {
        $health = app(CleanupReportExportArtifacts::class)->health();

        expect($health['oldest_pending_age_seconds'])->toBeGreaterThanOrEqual(0)
            ->and($health['oldest_pending_age_seconds'])->toBeLessThan(60);
    } finally {
        DB::table($artifactTable)->where('id', $probe->id)->delete();
    }
});

it('rejects invalid cleanup constructor intervals', function (): void {
    $this->useEngine();

    expect(static fn (): CleanupReportExportArtifacts => new CleanupReportExportArtifacts(staleWriterGraceSeconds: -1))->toThrow(InvalidArgumentException::class)
        ->and(static fn (): CleanupReportExportArtifacts => new CleanupReportExportArtifacts(cleanupLeaseSeconds: 0))->toThrow(InvalidArgumentException::class)
        ->and(static fn (): CleanupReportExportArtifacts => new CleanupReportExportArtifacts(tombstoneRetentionHours: 0))->toThrow(InvalidArgumentException::class)
        ->and(static fn (): CleanupReportExportArtifacts => new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: 0))->toThrow(InvalidArgumentException::class)
        ->and(static fn (): CleanupReportExportArtifacts => new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: -1))->toThrow(InvalidArgumentException::class)
        ->and(static fn (): CleanupReportExportArtifacts => new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: null))->not->toThrow(InvalidArgumentException::class)
        ->and(static fn (): CleanupReportExportArtifacts => new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: 3600))->not->toThrow(InvalidArgumentException::class);
});

it('fails closed at strict autocommit inside managed nested rolled-back and raw PDO transactions', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 autocommit guard');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $exportId = r3ArtRequestExport($owner, (string) $property->id);
    $disk = Storage::disk(config('commerce-support.filesystem.disk'));
    $exportPrefix = OwnerFilesystem::path($owner, 'signals/exports/' . $exportId);
    $zero = ['ready' => 0, 'retry' => 0, 'failed' => 0, 'expired' => 0];

    $outer = null;
    DB::transaction(static function () use (&$outer): void {
        $outer = app(ProcessReportExports::class)->run();
    });
    expect($outer)->toBe($zero)
        ->and(SignalReportExport::query()->forOwner()->whereKey($exportId)->value('status'))->toBe('pending')
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->count())->toBe(0)
        ->and($disk->allFiles($exportPrefix))->toBeEmpty();

    $nested = null;
    DB::transaction(static function () use (&$nested): void {
        DB::transaction(static function () use (&$nested): void {
            $nested = app(ProcessReportExports::class)->run();
        });
    });
    expect($nested)->toBe($zero)
        ->and(SignalReportExport::query()->forOwner()->whereKey($exportId)->value('status'))->toBe('pending')
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->count())->toBe(0)
        ->and($disk->allFiles($exportPrefix))->toBeEmpty();

    expect(static fn () => DB::transaction(static function (): void {
        app(ProcessReportExports::class)->run();

        throw new RuntimeException('r4 rollback probe');
    }))->toThrow(RuntimeException::class, 'r4 rollback probe');
    expect(SignalReportExport::query()->forOwner()->whereKey($exportId)->value('status'))->toBe('pending')
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->count())->toBe(0)
        ->and($disk->allFiles($exportPrefix))->toBeEmpty();

    $pdo = DB::connection()->getPdo();
    $pdo->beginTransaction();
    $raw = null;

    try {
        $raw = app(ProcessReportExports::class)->run();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    expect($raw)->toBe($zero)
        ->and(SignalReportExport::query()->forOwner()->whereKey($exportId)->value('status'))->toBe('pending')
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->count())->toBe(0)
        ->and($disk->allFiles($exportPrefix))->toBeEmpty();

    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1)
        ->and($disk->allFiles($exportPrefix))->not->toBeEmpty();
});

it('aborts before any storage write when the lease expires or the export is invalidated during generation', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 prewrite');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $real = app(AnalyticsRead::class);

    $leaseExport = r3ArtRequestExport($owner, (string) $property->id);
    $leaseFake = new class($real, $leaseExport) implements AnalyticsRead
    {
        public ?string $token = null;

        public function __construct(private AnalyticsRead $real, private string $exportId) {}

        public function query(AnalyticsQuery $specification): array
        {
            return $this->real->query($specification);
        }

        public function queryForExport(AnalyticsQuery $specification): array
        {
            $this->token = (string) SignalReportExport::query()->forOwner()->whereKey($this->exportId)->value('claim_token');
            SignalReportExport::query()->forOwner()->whereKey($this->exportId)->update(['lease_until' => CarbonImmutable::now()->subMinute()]);

            return $this->real->queryForExport($specification);
        }
    };
    app()->instance(AnalyticsRead::class, $leaseFake);
    $leaseCounts = app(ProcessReportExports::class)->run(1);
    app()->instance(AnalyticsRead::class, $real);
    $leaseArtifact = SignalReportExportArtifact::query()->forOwner()->where('export_id', $leaseExport)->where('claim_token', $leaseFake->token)->first();

    expect($leaseCounts['ready'])->toBe(0)
        ->and($leaseFake->token)->not->toBeNull()
        ->and(OwnerFilesystem::exists($owner, 'signals/exports/' . $leaseExport . '/' . $leaseFake->token . '.enc'))->toBeFalse()
        ->and($leaseArtifact?->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and($leaseArtifact?->write_started_at)->toBeNull()
        ->and($leaseArtifact?->writer_terminated_at)->not->toBeNull()
        ->and(SignalReportExport::query()->forOwner()->whereKey($leaseExport)->value('storage_path'))->toBeNull();

    SignalReportExport::query()->forOwner()->whereKey($leaseExport)->delete();

    $invalidatedExport = r3ArtRequestExport($owner, (string) $property->id);
    $invalidateFake = new class($real, $invalidatedExport) implements AnalyticsRead
    {
        public ?string $token = null;

        public function __construct(private AnalyticsRead $real, private string $exportId) {}

        public function query(AnalyticsQuery $specification): array
        {
            return $this->real->query($specification);
        }

        public function queryForExport(AnalyticsQuery $specification): array
        {
            $this->token = (string) SignalReportExport::query()->forOwner()->whereKey($this->exportId)->value('claim_token');
            SignalReportExport::query()->forOwner()->whereKey($this->exportId)->update(['invalidated_at' => CarbonImmutable::now()]);

            return $this->real->queryForExport($specification);
        }
    };
    app()->instance(AnalyticsRead::class, $invalidateFake);
    $invalidateCounts = app(ProcessReportExports::class)->run(1);
    app()->instance(AnalyticsRead::class, $real);
    $invalidateArtifact = SignalReportExportArtifact::query()->forOwner()->where('export_id', $invalidatedExport)->where('claim_token', $invalidateFake->token)->first();

    expect($invalidateCounts['ready'])->toBe(0)
        ->and(OwnerFilesystem::exists($owner, 'signals/exports/' . $invalidatedExport . '/' . $invalidateFake->token . '.enc'))->toBeFalse()
        ->and($invalidateArtifact?->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and($invalidateArtifact?->write_started_at)->toBeNull()
        ->and($invalidateArtifact?->writer_terminated_at)->not->toBeNull();
});

it('defers an unacknowledged retired writer then deletes bytes it writes before crashing without listing', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $now = CarbonImmutable::now();
    $exportId = (string) Str::uuid7();
    $token = (string) Str::uuid7();
    $artifact = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $token, ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->subSecond(),
        'write_started_at' => $now->subHours(3),
        'writer_terminated_at' => null,
        'content_bytes' => 21,
    ]);
    $path = 'signals/exports/' . $exportId . '/' . $token . '.enc';
    expect(OwnerFilesystem::exists($owner, $path))->toBeFalse();

    $originalDisk = r3ArtInstallSpy();

    try {
        R3ArtSpyAdapter::$listingMode = 'throws';
        $pass1 = (new CleanupReportExportArtifacts)->run(50);
        $afterPass1 = r3ArtFresh((string) $artifact->id);
        expect($pass1['deferred'])->toBeGreaterThanOrEqual(1)
            ->and(OwnerFilesystem::exists($owner, $path))->toBeFalse()
            ->and($afterPass1->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($afterPass1->last_failure_code)->toBe('writer_unacknowledged')
            ->and($afterPass1->writer_terminated_at)->toBeNull()
            ->and($afterPass1->purged_at)->toBeNull()
            ->and(R3ArtSpyAdapter::$listingCalls)->toBe(0);

        OwnerFilesystem::put($owner, $path, 'stalled-writer-bytes');
        expect(OwnerFilesystem::exists($owner, $path))->toBeTrue();

        r3ArtMakeDue((string) $artifact->id);
        $pass2 = (new CleanupReportExportArtifacts)->run(50);
        $afterPass2 = r3ArtFresh((string) $artifact->id);
        expect($pass2['deleted'])->toBeGreaterThanOrEqual(1)
            ->and($pass2['claimed'])->toBe($pass2['deleted'] + $pass2['already_absent'] + $pass2['retry'] + $pass2['deferred'])
            ->and($afterPass2->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($afterPass2->last_failure_code)->toBe('writer_unacknowledged')
            ->and($afterPass2->purged_at)->toBeNull()
            ->and(OwnerFilesystem::exists($owner, $path))->toBeFalse()
            ->and(R3ArtSpyAdapter::$listingCalls)->toBe(0);
    } finally {
        r3ArtRemoveSpy($originalDisk);
        [$artifactTable] = r3ArtTables();
        DB::table($artifactTable)->whereIn('id', [(string) $artifact->id])->delete();
    }

    expect(R3ArtSpyAdapter::$listingCalls)->toBe(0);
});

it('retains obligation for an unacknowledged writer absent after three hours without an enforced lifetime', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $now = CarbonImmutable::now();
    $exportId = (string) Str::uuid7();
    $token = (string) Str::uuid7();
    $artifact = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $token, ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->subSecond(),
        'write_started_at' => $now->subHours(3),
        'writer_terminated_at' => null,
        'content_bytes' => 11,
    ]);
    $path = 'signals/exports/' . $exportId . '/' . $token . '.enc';
    $originalDisk = r3ArtInstallSpy();

    try {
        R3ArtSpyAdapter::$listingMode = 'throws';
        $result = (new CleanupReportExportArtifacts)->run(50);
        $fresh = r3ArtFresh((string) $artifact->id);
        expect($result['deferred'])->toBeGreaterThanOrEqual(1)
            ->and($result['claimed'])->toBe($result['deleted'] + $result['already_absent'] + $result['retry'] + $result['deferred'])
            ->and($fresh->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($fresh->last_failure_code)->toBe('writer_unacknowledged')
            ->and($fresh->purged_at)->toBeNull()
            ->and($fresh->writer_terminated_at)->toBeNull()
            ->and(OwnerFilesystem::exists($owner, $path))->toBeFalse()
            ->and(R3ArtSpyAdapter::$listingCalls)->toBe(0);
    } finally {
        r3ArtRemoveSpy($originalDisk);
        [$artifactTable] = r3ArtTables();
        DB::table($artifactTable)->whereIn('id', [(string) $artifact->id])->delete();
    }
});

it('physically deletes bytes for an unacknowledged writer but retains the cleanup obligation', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $now = CarbonImmutable::now();
    $exportId = (string) Str::uuid7();
    $token = (string) Str::uuid7();
    $artifact = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $token, ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->subSecond(),
        'write_started_at' => $now->subMinutes(10),
        'writer_terminated_at' => null,
        'content_bytes' => 12,
    ]);
    $path = 'signals/exports/' . $exportId . '/' . $token . '.enc';
    OwnerFilesystem::put($owner, $path, 'unacknowledged-bytes');
    expect(OwnerFilesystem::exists($owner, $path))->toBeTrue();

    try {
        $result = (new CleanupReportExportArtifacts)->run(50);
        $fresh = r3ArtFresh((string) $artifact->id);
        expect($result['deleted'])->toBeGreaterThanOrEqual(1)
            ->and($result['claimed'])->toBe($result['deleted'] + $result['already_absent'] + $result['retry'] + $result['deferred'])
            ->and(OwnerFilesystem::exists($owner, $path))->toBeFalse()
            ->and($fresh->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($fresh->last_failure_code)->toBe('writer_unacknowledged')
            ->and($fresh->purged_at)->toBeNull();
    } finally {
        [$artifactTable] = r3ArtTables();
        DB::table($artifactTable)->whereIn('id', [(string) $artifact->id])->delete();
    }
});

it('deletes late bytes written after an earlier successful cleanup of an unacknowledged writer without listing', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $now = CarbonImmutable::now();
    $exportId = (string) Str::uuid7();
    $token = (string) Str::uuid7();
    $artifact = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $token, ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->subSecond(),
        'write_started_at' => $now->subMinutes(10),
        'writer_terminated_at' => null,
        'content_bytes' => 13,
    ]);
    $path = 'signals/exports/' . $exportId . '/' . $token . '.enc';
    OwnerFilesystem::put($owner, $path, 'first-bytes');
    $originalDisk = r3ArtInstallSpy();

    try {
        R3ArtSpyAdapter::$listingMode = 'throws';
        $first = (new CleanupReportExportArtifacts)->run(50);
        $afterFirst = r3ArtFresh((string) $artifact->id);
        expect($first['deleted'])->toBeGreaterThanOrEqual(1)
            ->and($afterFirst->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($afterFirst->last_failure_code)->toBe('writer_unacknowledged')
            ->and($afterFirst->purged_at)->toBeNull()
            ->and(OwnerFilesystem::exists($owner, $path))->toBeFalse()
            ->and(R3ArtSpyAdapter::$listingCalls)->toBe(0);

        OwnerFilesystem::put($owner, $path, 'late-resumed-bytes');
        expect(OwnerFilesystem::exists($owner, $path))->toBeTrue();

        r3ArtMakeDue((string) $artifact->id);
        $second = (new CleanupReportExportArtifacts)->run(50);
        $afterSecond = r3ArtFresh((string) $artifact->id);
        expect($second['deleted'])->toBeGreaterThanOrEqual(1)
            ->and($second['claimed'])->toBe($second['deleted'] + $second['already_absent'] + $second['retry'] + $second['deferred'])
            ->and(OwnerFilesystem::exists($owner, $path))->toBeFalse()
            ->and($afterSecond->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($afterSecond->last_failure_code)->toBe('writer_unacknowledged')
            ->and($afterSecond->purged_at)->toBeNull()
            ->and(R3ArtSpyAdapter::$listingCalls)->toBe(0);
    } finally {
        r3ArtRemoveSpy($originalDisk);
        [$artifactTable] = r3ArtTables();
        DB::table($artifactTable)->whereIn('id', [(string) $artifact->id])->delete();
    }
});

it('retires a retained unacknowledged artifact to deleted once writer termination is acknowledged and prunes its tombstone', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $now = CarbonImmutable::now();
    $exportId = (string) Str::uuid7();
    $token = (string) Str::uuid7();
    $artifact = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $token, ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->subSecond(),
        'write_started_at' => $now->subHours(3),
        'writer_terminated_at' => null,
        'content_bytes' => 14,
    ]);

    try {
        $first = (new CleanupReportExportArtifacts)->run(50);
        $retained = r3ArtFresh((string) $artifact->id);
        expect($first['deferred'])->toBeGreaterThanOrEqual(1)
            ->and($retained->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($retained->last_failure_code)->toBe('writer_unacknowledged');

        SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
            'writer_terminated_at' => CarbonImmutable::now(),
            'cleanup_available_at' => CarbonImmutable::now()->subSecond(),
        ]);

        $second = (new CleanupReportExportArtifacts)->run(50);
        $fresh = r3ArtFresh((string) $artifact->id);
        expect($second['already_absent'])->toBeGreaterThanOrEqual(1)
            ->and($fresh->status)->toBe(ReportExportArtifactStatus::Deleted)
            ->and($fresh->purged_at)->not->toBeNull()
            ->and($fresh->last_failure_code)->toBeNull();

        SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
            'purged_at' => CarbonImmutable::now()->subHours(25),
        ]);

        (new CleanupReportExportArtifacts(tombstoneRetentionHours: 24))->run(50);

        expect(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->exists())->toBeFalse();
    } finally {
        [$artifactTable] = r3ArtTables();
        DB::table($artifactTable)->whereIn('id', [(string) $artifact->id])->delete();
    }
});

it('retains before and retires after an enforced maximum writer lifetime and prunes its tombstone', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();

    expect(static fn (): CleanupReportExportArtifacts => new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: 0))->toThrow(InvalidArgumentException::class)
        ->and(static fn (): CleanupReportExportArtifacts => new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: -1))->toThrow(InvalidArgumentException::class)
        ->and(new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: null))->toBeInstanceOf(CleanupReportExportArtifacts::class)
        ->and(new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: 3600))->toBeInstanceOf(CleanupReportExportArtifacts::class);

    $now = CarbonImmutable::now();
    $exportId = (string) Str::uuid7();
    $token = (string) Str::uuid7();
    $artifact = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $token, ReportExportArtifactStatus::CleanupPending, [
        'cleanup_available_at' => $now->subSecond(),
        'write_started_at' => $now->subMinutes(30),
        'writer_terminated_at' => null,
        'content_bytes' => 15,
    ]);
    $presentId = null;

    try {
        $before = (new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: 3600))->run(50);
        $beforeFresh = r3ArtFresh((string) $artifact->id);
        expect($before['deferred'])->toBeGreaterThanOrEqual(1)
            ->and($beforeFresh->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($beforeFresh->last_failure_code)->toBe('writer_unacknowledged')
            ->and($beforeFresh->purged_at)->toBeNull();

        SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
            'write_started_at' => CarbonImmutable::now()->subHours(2),
            'cleanup_available_at' => CarbonImmutable::now()->subSecond(),
        ]);

        $afterAbsent = (new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: 3600))->run(50);
        $afterAbsentFresh = r3ArtFresh((string) $artifact->id);
        expect($afterAbsent['already_absent'])->toBeGreaterThanOrEqual(1)
            ->and($afterAbsentFresh->status)->toBe(ReportExportArtifactStatus::Deleted)
            ->and($afterAbsentFresh->purged_at)->not->toBeNull()
            ->and($afterAbsentFresh->last_failure_code)->toBeNull();

        $exportPresent = (string) Str::uuid7();
        $tokenPresent = (string) Str::uuid7();
        $present = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportPresent, $tokenPresent, ReportExportArtifactStatus::CleanupPending, [
            'cleanup_available_at' => CarbonImmutable::now()->subSecond(),
            'write_started_at' => CarbonImmutable::now()->subHours(2),
            'writer_terminated_at' => null,
            'content_bytes' => 16,
        ]);
        $presentId = (string) $present->id;
        $presentPath = 'signals/exports/' . $exportPresent . '/' . $tokenPresent . '.enc';
        OwnerFilesystem::put($owner, $presentPath, 'enforced-lifetime-bytes');

        $afterPresent = (new CleanupReportExportArtifacts(enforcedMaxWriterLifetimeSeconds: 3600))->run(50);
        $afterPresentFresh = r3ArtFresh((string) $present->id);
        expect($afterPresent['deleted'])->toBeGreaterThanOrEqual(1)
            ->and(OwnerFilesystem::exists($owner, $presentPath))->toBeFalse()
            ->and($afterPresentFresh->status)->toBe(ReportExportArtifactStatus::Deleted)
            ->and($afterPresentFresh->purged_at)->not->toBeNull()
            ->and($afterPresentFresh->last_failure_code)->toBeNull();

        SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->update([
            'purged_at' => CarbonImmutable::now()->subHours(25),
        ]);
        SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($present->id)->update([
            'purged_at' => CarbonImmutable::now()->subHours(25),
        ]);

        (new CleanupReportExportArtifacts(tombstoneRetentionHours: 24, enforcedMaxWriterLifetimeSeconds: 3600))->run(50);

        expect(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifact->id)->exists())->toBeFalse()
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($present->id)->exists())->toBeFalse();
    } finally {
        [$artifactTable] = r3ArtTables();
        DB::table($artifactTable)->whereIn('id', array_filter([(string) $artifact->id, $presentId]))->delete();
    }
});

it('reinserts a cleanup obligation when storage fails after tombstone pruning and then deletes the bytes', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 postwrite prune');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $exportId = r3ArtRequestExport($owner, (string) $property->id);
    [$artifactTable, $exportTable] = r3ArtTables();
    $originalDisk = r3ArtInstallSpy();

    try {
        R3ArtSpyAdapter::$writeMode = 'throws_after_write';
        R3ArtSpyAdapter::$writeCallback = static function () use ($artifactTable, $exportTable, $exportId): void {
            DB::table($artifactTable)->where('export_id', $exportId)->delete();
            DB::table($exportTable)->where('id', $exportId)->delete();
        };
        $counts = app(ProcessReportExports::class)->run(1);
        R3ArtSpyAdapter::$writeMode = 'ok';
        R3ArtSpyAdapter::$writeCallback = null;

        $reinserted = SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->first();
        $path = (string) $reinserted?->storage_path;

        expect($counts['ready'])->toBe(0)
            ->and($reinserted)->not->toBeNull()
            ->and($reinserted?->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($reinserted?->owner_type)->toBe($owner->getMorphClass())
            ->and($reinserted?->owner_id)->toBe((string) $owner->getKey())
            ->and($reinserted?->storage_path)->toBe('signals/exports/' . $exportId . '/' . $reinserted->claim_token . '.enc')
            ->and(Str::contains($path, 'signals/exports/' . $exportId . '/'))->toBeTrue()
            ->and($reinserted?->write_started_at)->not->toBeNull()
            ->and($reinserted?->writer_terminated_at)->not->toBeNull()
            ->and($reinserted?->retired_at)->not->toBeNull()
            ->and($reinserted?->cleanup_available_at)->not->toBeNull()
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($exportId)->exists())->toBeFalse()
            ->and(OwnerFilesystem::exists($owner, $path))->toBeTrue();

        $deletedCount = 0;

        for ($pass = 0; $pass < 25; $pass++) {
            $deletedCount += app(CleanupReportExportArtifacts::class)->run(50)['deleted'];

            if (r3ArtFresh((string) $reinserted->id)->status === ReportExportArtifactStatus::Deleted) {
                break;
            }
        }

        expect($deletedCount)->toBeGreaterThanOrEqual(1)
            ->and(r3ArtFresh((string) $reinserted->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
            ->and(OwnerFilesystem::exists($owner, $path))->toBeFalse();
    } finally {
        R3ArtSpyAdapter::$writeMode = 'ok';
        R3ArtSpyAdapter::$writeCallback = null;
        r3ArtRemoveSpy($originalDisk);
    }
});

it('protects unacknowledged tombstones from pruning until the enforced maximum lifetime elapses', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $now = CarbonImmutable::now();

    $unacknowledgedRecent = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), (string) Str::uuid7(), (string) Str::uuid7(), ReportExportArtifactStatus::Deleted, [
        'write_started_at' => $now->subMinutes(30),
        'writer_terminated_at' => null,
        'purged_at' => $now->subHours(25),
    ]);
    $acknowledgedRecent = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), (string) Str::uuid7(), (string) Str::uuid7(), ReportExportArtifactStatus::Deleted, [
        'write_started_at' => $now->subHours(25),
        'writer_terminated_at' => $now->subHours(24),
        'purged_at' => $now->subHours(25),
    ]);
    $unacknowledgedOld = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), (string) Str::uuid7(), (string) Str::uuid7(), ReportExportArtifactStatus::Deleted, [
        'write_started_at' => $now->subHours(200),
        'writer_terminated_at' => null,
        'purged_at' => $now->subHours(200),
    ]);

    try {
        $defaultResult = (new CleanupReportExportArtifacts(tombstoneRetentionHours: 24))->run(50);

        expect($defaultResult['pruned_tombstones'])->toBeGreaterThanOrEqual(1)
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($unacknowledgedRecent->id)->exists())->toBeTrue()
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($acknowledgedRecent->id)->exists())->toBeFalse()
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($unacknowledgedOld->id)->exists())->toBeTrue();

        $enforcedResult = (new CleanupReportExportArtifacts(tombstoneRetentionHours: 24, enforcedMaxWriterLifetimeSeconds: 3600))->run(50);

        expect($enforcedResult['pruned_tombstones'])->toBeGreaterThanOrEqual(1)
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($unacknowledgedRecent->id)->exists())->toBeTrue()
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($unacknowledgedOld->id)->exists())->toBeFalse();
    } finally {
        [$artifactTable] = r3ArtTables();
        DB::table($artifactTable)->whereIn('id', [(string) $unacknowledgedRecent->id, (string) $acknowledgedRecent->id, (string) $unacknowledgedOld->id])->delete();
    }
});

it('retires allocated artifacts of expired exports at the stale writer deadline from the injected clock', function (): void {
    $this->useEngine();
    r3ArtDrain();
    $property = $this->engineProperty('R4 expired allocated');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $exportId = r3ArtRequestExport($owner, (string) $property->id);
    $now = CarbonImmutable::now();
    $token = (string) Str::uuid7();
    $leaseUntil = $now->addMinutes(10);
    $artifact = r3ArtArtifact($owner->getMorphClass(), $owner->getKey(), $exportId, $token, ReportExportArtifactStatus::Allocated, [
        'lease_until' => $leaseUntil,
    ]);
    SignalReportExport::query()->withoutOwnerScope()->whereKey($exportId)->update([
        'status' => 'processing',
        'claim_token' => $token,
        'lease_until' => $leaseUntil,
        'attempts' => 1,
        'expires_at' => $now->subMinute(),
    ]);

    try {
        CarbonImmutable::setTestNow($now);
        $counts = app(ProcessReportExports::class)->run(1);
    } finally {
        CarbonImmutable::setTestNow();
    }

    $expectedDeadline = $leaseUntil->addSeconds(60);
    $fresh = r3ArtFresh((string) $artifact->id);

    expect($counts['expired'])->toBe(1)
        ->and($counts['ready'])->toBe(0)
        ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($exportId)->exists())->toBeFalse()
        ->and($fresh->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and($fresh->retired_at?->timestamp)->toBe($now->timestamp)
        ->and($fresh->cleanup_available_at?->timestamp)->toBe($expectedDeadline->timestamp)
        ->and($fresh->cleanup_available_at?->greaterThan($now))->toBeTrue()
        ->and($fresh->lease_until)->toBeNull();

    [$artifactTable] = r3ArtTables();
    DB::table($artifactTable)->where('id', $artifact->id)->delete();
});

it('resurrects a deleted artifact when publishClaim lands after cleanup deleted it post-write', function (): void {
    $this->useEngine();
    r3ArtDrain();
    $property = $this->engineProperty('R4 postwrite deleted');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $exportId = r3ArtRequestExport($owner, (string) $property->id);
    [$artifactTable] = r3ArtTables();
    $originalDisk = r3ArtInstallSpy();

    try {
        R3ArtSpyAdapter::$writeMode = 'ok';
        R3ArtSpyAdapter::$writeCallback = static function (string $path) use ($artifactTable): void {
            $token = Str::afterLast(Str::beforeLast($path, '.enc'), '/');
            DB::table($artifactTable)->where('claim_token', $token)->update([
                'status' => ReportExportArtifactStatus::Deleted->value,
                'purged_at' => CarbonImmutable::now(),
                'cleanup_token' => (string) Str::uuid7(),
                'lease_until' => null,
            ]);
        };
        $counts = app(ProcessReportExports::class)->run(1);
        R3ArtSpyAdapter::$writeCallback = null;

        $artifact = SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $exportId)->sole();
        $path = (string) $artifact->storage_path;

        expect($counts['ready'])->toBe(0)
            ->and($artifact->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($artifact->purged_at)->toBeNull()
            ->and($artifact->writer_terminated_at)->not->toBeNull()
            ->and($artifact->write_started_at)->not->toBeNull()
            ->and($artifact->cleanup_available_at?->lessThanOrEqualTo(CarbonImmutable::now()))->toBeTrue()
            ->and($artifact->content_bytes)->toBeGreaterThan(0)
            ->and(OwnerFilesystem::exists($owner, $path))->toBeTrue();

        $deletedCount = 0;

        for ($pass = 0; $pass < 25; $pass++) {
            $deletedCount += app(CleanupReportExportArtifacts::class)->run(50)['deleted'];

            if (r3ArtFresh((string) $artifact->id)->status === ReportExportArtifactStatus::Deleted) {
                break;
            }
        }

        expect($deletedCount)->toBeGreaterThanOrEqual(1)
            ->and(r3ArtFresh((string) $artifact->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
            ->and(OwnerFilesystem::exists($owner, $path))->toBeFalse();
    } finally {
        R3ArtSpyAdapter::$writeMode = 'ok';
        R3ArtSpyAdapter::$writeCallback = null;
        r3ArtRemoveSpy($originalDisk);
    }
});

it('reinserts a pruned tombstone when publishClaim lands after export and artifact rows were pruned post-write', function (): void {
    $this->useEngine();
    r3ArtDrain();
    $property = $this->engineProperty('R4 postwrite pruned');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $exportId = r3ArtRequestExport($owner, (string) $property->id);
    [$artifactTable, $exportTable] = r3ArtTables();
    $originalDisk = r3ArtInstallSpy();

    try {
        R3ArtSpyAdapter::$writeMode = 'ok';
        R3ArtSpyAdapter::$writeCallback = static function (string $path) use ($artifactTable, $exportTable, $exportId): void {
            DB::table($artifactTable)->where('export_id', $exportId)->delete();
            DB::table($exportTable)->where('id', $exportId)->delete();
        };
        $counts = app(ProcessReportExports::class)->run(1);
        R3ArtSpyAdapter::$writeCallback = null;

        $reinserted = SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $exportId)->sole();
        $path = (string) $reinserted->storage_path;

        expect($counts['ready'])->toBe(0)
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($exportId)->exists())->toBeFalse()
            ->and($reinserted->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($reinserted->owner_type)->toBe($owner->getMorphClass())
            ->and($reinserted->owner_id)->toBe((string) $owner->getKey())
            ->and($reinserted->writer_terminated_at)->not->toBeNull()
            ->and($reinserted->content_bytes)->toBeGreaterThan(0)
            ->and($reinserted->storage_path)->toBe('signals/exports/' . $exportId . '/' . $reinserted->claim_token . '.enc')
            ->and(OwnerFilesystem::exists($owner, $path))->toBeTrue();

        $deletedCount = 0;

        for ($pass = 0; $pass < 25; $pass++) {
            $deletedCount += app(CleanupReportExportArtifacts::class)->run(50)['deleted'];

            if (r3ArtFresh((string) $reinserted->id)->status === ReportExportArtifactStatus::Deleted) {
                break;
            }
        }

        expect($deletedCount)->toBeGreaterThanOrEqual(1)
            ->and(r3ArtFresh((string) $reinserted->id)->status)->toBe(ReportExportArtifactStatus::Deleted)
            ->and(OwnerFilesystem::exists($owner, $path))->toBeFalse();
    } finally {
        R3ArtSpyAdapter::$writeMode = 'ok';
        R3ArtSpyAdapter::$writeCallback = null;
        r3ArtRemoveSpy($originalDisk);
    }
});

it('stops the loop without writing bytes when generation leaks a transaction', function (): void {
    $this->useEngine();
    r3ArtDrain();
    $property = $this->engineProperty('R4 leaked transaction');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r3ArtSeedEvents((string) $property->id);
    $firstExportId = r3ArtRequestExport($owner, (string) $property->id);
    $secondExportId = r3ArtRequestExport($owner, (string) $property->id);
    $real = app(AnalyticsRead::class);
    $fake = new class($real, $firstExportId) implements AnalyticsRead
    {
        public ?string $token = null;

        public bool $leaked = false;

        public function __construct(private AnalyticsRead $real, private string $exportId) {}

        public function query(AnalyticsQuery $specification): array
        {
            return $this->real->query($specification);
        }

        public function queryForExport(AnalyticsQuery $specification): array
        {
            if (! $this->leaked) {
                $this->token = (string) SignalReportExport::query()->withoutOwnerScope()->whereKey($this->exportId)->value('claim_token');
                DB::beginTransaction();
                $this->leaked = true;
            }

            return $this->real->queryForExport($specification);
        }
    };
    app()->instance(AnalyticsRead::class, $fake);
    $disk = Storage::disk(config('commerce-support.filesystem.disk'));
    $counts = null;

    try {
        $counts = app(ProcessReportExports::class)->run(2);
    } finally {
        app()->instance(AnalyticsRead::class, $real);

        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }

    $artifact = SignalReportExportArtifact::query()->withoutOwnerScope()
        ->where('export_id', $firstExportId)->where('claim_token', $fake->token)->first();

    expect($counts)->toBe(['ready' => 0, 'retry' => 0, 'failed' => 0, 'expired' => 0])
        ->and($fake->leaked)->toBeTrue()
        ->and($fake->token)->not->toBeNull()
        ->and($disk->allFiles(OwnerFilesystem::path($owner, 'signals/exports/' . $firstExportId)))->toBeEmpty()
        ->and($disk->allFiles(OwnerFilesystem::path($owner, 'signals/exports/' . $secondExportId)))->toBeEmpty()
        ->and($artifact?->status)->toBe(ReportExportArtifactStatus::Allocated)
        ->and($artifact?->write_started_at)->toBeNull()
        ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($secondExportId)->value('status'))->toBe('pending')
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $secondExportId)->exists())->toBeFalse();

    [$artifactTable, $exportTable] = r3ArtTables();
    DB::table($artifactTable)->whereIn('export_id', [$firstExportId, $secondExportId])->delete();
    DB::table($exportTable)->whereIn('id', [$firstExportId, $secondExportId])->delete();
});
