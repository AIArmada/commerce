<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerReference;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\CleanupReportExportArtifacts;
use AIArmada\Signals\Features\Reporting\Actions\InvalidateReportExports;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportExports;
use AIArmada\Signals\Features\Reporting\Actions\RequestReportExport;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Queries\ReadReportExport;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Tests\Support\EngineRace;

uses(SignalsEngineTestCase::class);

final class R4ExportReadSpyAdapter extends LocalFilesystemAdapter
{
    public static ?int $transactionLevel = null;

    public static ?bool $pdoInTransaction = null;

    public static ?string $readStreamBehavior = null;

    public static ?Closure $readStreamHook = null;

    public static mixed $openedHandle = null;

    public static function reset(): void
    {
        self::$transactionLevel = null;
        self::$pdoInTransaction = null;
        self::$readStreamBehavior = null;
        self::$readStreamHook = null;
        self::$openedHandle = null;
    }

    public function readStream(string $path)
    {
        $connection = DB::connection();
        self::$transactionLevel = $connection->transactionLevel();
        self::$pdoInTransaction = $connection->getPdo()->inTransaction();

        if (self::$readStreamHook !== null) {
            (self::$readStreamHook)($path);
        }

        $handle = match (self::$readStreamBehavior) {
            'null' => null,
            'false' => false,
            'throw' => throw new RuntimeException('r4 read failure'),
            default => parent::readStream($path),
        };

        self::$openedHandle = $handle;

        return $handle;
    }
}

final class R4AlternateRequester extends User {}

function r4AllowExport(): void
{
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
}

/** @return array{export: SignalReportExport, artifact: SignalReportExportArtifact, path: string, payload: string} */
function r4ExportFixture(Model $requester, string $propertyId, string $payload = '{"rows":[{"path":"/r4"}]}'): array
{
    $token = (string) Str::uuid7();
    $exportId = (string) Str::uuid7();
    $path = 'signals/exports/' . $exportId . '/' . $token . '.enc';
    $now = CarbonImmutable::now();

    $export = SignalReportExport::query()->create([
        'requester_type' => $requester->getMorphClass(),
        'requester_id' => (string) $requester->getKey(),
        'tracked_property_id' => $propertyId,
        'query_specification' => ['report_name' => 'Event Explorer', 'report_type' => 'event_explorer', 'report_id' => null, 'fingerprint' => null, 'from' => '2026-10-01', 'until' => '2026-10-01', 'segment_id' => null, 'settings' => ['metric' => 'count']],
        'format' => 'json',
        'status' => 'ready',
        'attempts' => 1,
        'available_at' => $now,
        'expires_at' => $now->addDay(),
        'row_count' => 1,
        'content_bytes' => mb_strlen($payload, '8bit'),
        'storage_path' => $path,
    ]);

    $artifact = SignalReportExportArtifact::query()->create([
        'export_id' => $export->id,
        'claim_token' => $token,
        'storage_path' => $path,
        'status' => ReportExportArtifactStatus::Published,
        'content_bytes' => mb_strlen($payload, '8bit'),
    ]);

    $owner = OwnerReference::fromTypeAndId($export->owner_type, $export->owner_id);
    OwnerFilesystem::put($owner, $path, Crypt::encryptString($payload) . "\n");

    return ['export' => $export, 'artifact' => $artifact, 'path' => $path, 'payload' => $payload];
}

/** @return array{0: string, 1: Throwable|null} */
function r4CaptureDownload(Closure $stream): array
{
    ob_start();
    $error = null;

    try {
        $stream();
    } catch (Throwable $exception) {
        $error = $exception;
    }

    return [(string) ob_get_clean(), $error];
}

/** @param list<string> $artifactIds */
function r4DeleteArtifactRows(array $artifactIds): void
{
    $artifactTable = (new SignalReportExportArtifact)->getTable();

    foreach (array_chunk($artifactIds, 500) as $chunk) {
        DB::table($artifactTable)->whereIn('id', $chunk)->delete();
    }
}

function r4InstallReadSpy(): mixed
{
    $original = config('commerce-support.filesystem.disk');
    $defaultDisk = (string) config('filesystems.default');
    $root = (string) config('filesystems.disks.' . $defaultDisk . '.root');

    if ($root === '') {
        $root = storage_path('app/private');
    }

    Storage::extend('r4-export-read-spy', static function ($app, array $config): FilesystemAdapter {
        $config['throw'] = false;
        $adapter = new R4ExportReadSpyAdapter((string) $config['root']);

        return new FilesystemAdapter(new Filesystem($adapter), $adapter, $config);
    });
    config()->set('filesystems.disks.r4-export-read-spy', ['driver' => 'r4-export-read-spy', 'root' => $root, 'throw' => false]);
    config()->set('commerce-support.filesystem.disk', 'r4-export-read-spy');
    Storage::forgetDisk('r4-export-read-spy');
    R4ExportReadSpyAdapter::reset();

    return $original;
}

function r4RemoveReadSpy(mixed $original): void
{
    config()->set('commerce-support.filesystem.disk', $original);
    Storage::forgetDisk('r4-export-read-spy');
    R4ExportReadSpyAdapter::reset();
}

/**
 * @param  list<array{owner_type: string|null, owner_id: string|null, property_id: string, status: string, artifact_status: ReportExportArtifactStatus, lease_until: CarbonImmutable|null}>  $specs
 * @return list<array{export_id: string, artifact_id: string, owner_type: string|null, owner_id: string|null, property_id: string, status: string, artifact_status: ReportExportArtifactStatus, lease_until: CarbonImmutable|null, storage_path: string, claim_token: string|null}>
 */
function r4InsertPairs(array $specs, string $requesterType, string $requesterId): array
{
    $now = CarbonImmutable::now();
    $exports = [];
    $artifacts = [];
    $results = [];

    foreach ($specs as $spec) {
        $exportId = (string) Str::uuid7();
        $artifactId = (string) Str::uuid7();
        $token = (string) Str::uuid7();
        $path = 'signals/exports/' . $exportId . '/' . $token . '.enc';
        $processing = $spec['status'] === 'processing';
        $claimToken = $processing ? $token : null;

        $exports[] = [
            'id' => $exportId,
            'owner_type' => $spec['owner_type'],
            'owner_id' => $spec['owner_id'],
            'requester_type' => $requesterType,
            'requester_id' => $requesterId,
            'tracked_property_id' => $spec['property_id'],
            'query_specification' => json_encode(['report_name' => 'Event Explorer', 'report_type' => 'event_explorer', 'report_id' => null, 'fingerprint' => null, 'from' => '2026-10-01', 'until' => '2026-10-01', 'segment_id' => null, 'settings' => ['metric' => 'count']], JSON_THROW_ON_ERROR),
            'format' => 'json',
            'status' => $spec['status'],
            'attempts' => 1,
            'available_at' => $now,
            'expires_at' => $now->addDay(),
            'row_count' => 1,
            'content_bytes' => 12,
            'claim_token' => $claimToken,
            'lease_until' => $processing ? $spec['lease_until'] : null,
            'storage_path' => $processing ? null : $path,
            'invalidated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $artifacts[] = [
            'id' => $artifactId,
            'owner_type' => $spec['owner_type'],
            'owner_id' => $spec['owner_id'],
            'export_id' => $exportId,
            'claim_token' => $token,
            'storage_path' => $path,
            'status' => $spec['artifact_status']->value,
            'content_bytes' => 12,
            'lease_until' => $spec['artifact_status'] === ReportExportArtifactStatus::Allocated ? $spec['lease_until'] : null,
            'cleanup_token' => null,
            'cleanup_attempts' => 0,
            'cleanup_available_at' => null,
            'last_failure_code' => null,
            'retired_at' => null,
            'purged_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $results[] = [
            'export_id' => $exportId,
            'artifact_id' => $artifactId,
            'owner_type' => $spec['owner_type'],
            'owner_id' => $spec['owner_id'],
            'property_id' => $spec['property_id'],
            'status' => $spec['status'],
            'artifact_status' => $spec['artifact_status'],
            'lease_until' => $spec['lease_until'],
            'storage_path' => $path,
            'claim_token' => $claimToken,
        ];
    }

    $exportTable = (new SignalReportExport)->getTable();
    $artifactTable = (new SignalReportExportArtifact)->getTable();

    foreach (array_chunk($exports, 100) as $chunk) {
        DB::table($exportTable)->insert($chunk);
    }

    foreach (array_chunk($artifacts, 100) as $chunk) {
        DB::table($artifactTable)->insert($chunk);
    }

    return $results;
}

it('fails closed with zero bytes when consent withdrawal invalidates the export after closure creation', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 invalidated download');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $consent = app(ManageSignalConsent::class);
    $consent->grant($property->id, 'r4-withdraw-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $fixture = r4ExportFixture($owner, $property->id);
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);

    expect($consent->withdraw($property->id, 'r4-withdraw-subject'))->toBeTrue();

    [$output, $error] = r4CaptureDownload($download['stream']);

    expect($error)->toBeInstanceOf(ModelNotFoundException::class)
        ->and($output)->toBe('');
});

it('fails closed with zero bytes when report view or export permission is revoked after closure creation', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 revoked permissions');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $state = (object) ['view' => true, 'export' => true];
    Gate::define(SignalPermission::ReportView, static fn (): bool => $state->view);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => $state->export);
    $fixture = r4ExportFixture($owner, $property->id);
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);

    $state->view = false;
    [$viewOutput, $viewError] = r4CaptureDownload($download['stream']);
    $state->view = true;
    $state->export = false;
    [$exportOutput, $exportError] = r4CaptureDownload($download['stream']);

    expect($viewError)->toBeInstanceOf(AuthorizationException::class)
        ->and($viewOutput)->toBe('')
        ->and($exportError)->toBeInstanceOf(AuthorizationException::class)
        ->and($exportOutput)->toBe('');
});

it('fails closed with zero bytes when the requester is deleted after closure creation', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 deleted requester');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $fixture = r4ExportFixture($owner, $property->id);
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);

    DB::table('users')->where('id', $owner->getKey())->delete();

    [$output, $error] = r4CaptureDownload($download['stream']);

    expect($error)->toBeInstanceOf(AuthorizationException::class)
        ->and($output)->toBe('');
});

it('fails closed with zero bytes when the export expires after closure creation', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 expired download');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $fixture = r4ExportFixture($owner, $property->id);
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);

    SignalReportExport::query()->withoutOwnerScope()->whereKey($fixture['export']->id)
        ->update(['expires_at' => CarbonImmutable::now()->subSecond()]);

    [$output, $error] = r4CaptureDownload($download['stream']);

    expect($error)->toBeInstanceOf(ModelNotFoundException::class)
        ->and($output)->toBe('');
});

it('fails closed with zero bytes when the published artifact is retired after closure creation', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 retired artifact');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $fixture = r4ExportFixture($owner, $property->id);
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);

    SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($fixture['artifact']->id)
        ->update(['status' => ReportExportArtifactStatus::CleanupPending->value, 'retired_at' => CarbonImmutable::now()]);
    [$pendingOutput, $pendingError] = r4CaptureDownload($download['stream']);
    SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($fixture['artifact']->id)
        ->update(['status' => ReportExportArtifactStatus::Deleted->value]);
    [$deletedOutput, $deletedError] = r4CaptureDownload($download['stream']);

    expect($pendingError)->toBeInstanceOf(ModelNotFoundException::class)
        ->and($pendingOutput)->toBe('')
        ->and($deletedError)->toBeInstanceOf(ModelNotFoundException::class)
        ->and($deletedOutput)->toBe('');
});

it('closes the opened handle with zero bytes when invalidation commits during readStream', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R5 invalidation during readStream');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $fixture = r4ExportFixture($owner, $property->id, '{"rows":[{"path":"/r5/invalidate"}]}');
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);
    $originalDisk = r4InstallReadSpy();

    try {
        R4ExportReadSpyAdapter::$readStreamHook = static function () use ($property): void {
            app(InvalidatePropertyExports::class)->invalidate($property->id);
        };
        [$output, $error] = r4CaptureDownload($download['stream']);
        $openedHandle = R4ExportReadSpyAdapter::$openedHandle;
    } finally {
        r4RemoveReadSpy($originalDisk);
    }

    expect($error)->toBeInstanceOf(ModelNotFoundException::class)
        ->and($output)->toBe('')
        ->and($openedHandle)->not->toBeNull()
        ->and(is_resource($openedHandle))->toBeFalse();
});

it('closes the opened handle with zero bytes when export permission is revoked during readStream', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R5 permission revocation during readStream');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $fixture = r4ExportFixture($owner, $property->id, '{"rows":[{"path":"/r5/permission"}]}');
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);
    $originalDisk = r4InstallReadSpy();

    try {
        R4ExportReadSpyAdapter::$readStreamHook = static function (): void {
            Gate::define(SignalPermission::ReportExport, static fn (): bool => false);
        };
        [$output, $error] = r4CaptureDownload($download['stream']);
        $openedHandle = R4ExportReadSpyAdapter::$openedHandle;
    } finally {
        r4RemoveReadSpy($originalDisk);
    }

    expect($error)->toBeInstanceOf(AuthorizationException::class)
        ->and($output)->toBe('')
        ->and($openedHandle)->not->toBeNull()
        ->and(is_resource($openedHandle))->toBeFalse();
});

it('closes the opened handle with zero bytes when the published artifact is retired during readStream', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R5 artifact retirement during readStream');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $fixture = r4ExportFixture($owner, $property->id, '{"rows":[{"path":"/r5/artifact"}]}');
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);
    $originalDisk = r4InstallReadSpy();

    try {
        R4ExportReadSpyAdapter::$readStreamHook = static function () use ($fixture): void {
            SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($fixture['artifact']->id)
                ->update(['status' => ReportExportArtifactStatus::CleanupPending->value]);
        };
        [$output, $error] = r4CaptureDownload($download['stream']);
        $openedHandle = R4ExportReadSpyAdapter::$openedHandle;
    } finally {
        r4RemoveReadSpy($originalDisk);
        r4DeleteArtifactRows([(string) $fixture['artifact']->id]);
    }

    expect($error)->toBeInstanceOf(ModelNotFoundException::class)
        ->and($output)->toBe('')
        ->and($openedHandle)->not->toBeNull()
        ->and(is_resource($openedHandle))->toBeFalse();
});

it('fails closed with zero bytes when owner context switches or the tracked property is deleted after closure creation', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 scope changed');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $fixture = r4ExportFixture($owner, $property->id);
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);
    $otherOwner = User::query()->create([
        'name' => 'R4 Other Owner',
        'email' => 'r4-other-' . Str::lower(Str::random(12)) . '@example.com',
        'password' => 'secret',
    ]);

    [$switchedOutput, $switchedError] = OwnerContext::withOwner(
        $otherOwner,
        static fn (): array => r4CaptureDownload($download['stream']),
    );
    DB::table((new TrackedProperty)->getTable())->where('id', $property->id)->delete();
    [$deletedOutput, $deletedError] = r4CaptureDownload($download['stream']);

    expect($switchedError)->toBeInstanceOf(ModelNotFoundException::class)
        ->and($switchedOutput)->toBe('')
        ->and($deletedError)->toBeInstanceOf(ModelNotFoundException::class)
        ->and($deletedOutput)->toBe('');
});

it('streams a valid deferred download with exact decrypted payload and zero active transactions while reading', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 valid download');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $payload = '{"rows":[{"path":"/r4/valid"}],"currency":"MYR"}';
    $split = intdiv(mb_strlen($payload, '8bit'), 2);
    $fixture = r4ExportFixture($owner, $property->id, $payload);
    OwnerFilesystem::put(
        $owner,
        $fixture['path'],
        Crypt::encryptString(mb_substr($payload, 0, $split, '8bit')) . "\n" . Crypt::encryptString(mb_substr($payload, $split, null, '8bit')) . "\n",
    );
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);
    $originalDisk = r4InstallReadSpy();

    try {
        [$output, $error] = r4CaptureDownload($download['stream']);
        $capturedLevel = R4ExportReadSpyAdapter::$transactionLevel;
        $capturedPdo = R4ExportReadSpyAdapter::$pdoInTransaction;
    } finally {
        r4RemoveReadSpy($originalDisk);
    }

    expect($error)->toBeNull()
        ->and($download['format'])->toBe('json')
        ->and($output)->toBe($payload)
        ->and($capturedLevel)->toBe(0)
        ->and($capturedPdo)->toBeFalse()
        ->and(DB::connection()->transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
});

it('invalidates five hundred property exports in constant queries with bounded memory and owner isolation', function (): void {
    $this->useEngine();
    $propertyA = $this->engineProperty('R4 bulk invalidate a');
    $propertyB = $this->engineProperty('R4 bulk invalidate b');
    $ownerA = $this->engineOwner;
    expect($ownerA)->not->toBeNull();
    $ownerB = User::query()->create([
        'name' => 'R4 Bulk Owner B',
        'email' => 'r4-bulk-b-' . Str::lower(Str::random(12)) . '@example.com',
        'password' => 'secret',
    ]);
    $ownerAType = $ownerA->getMorphClass();
    $ownerAId = (string) $ownerA->getKey();
    $ownerBType = $ownerB->getMorphClass();
    $ownerBId = (string) $ownerB->getKey();
    $leaseUntil = CarbonImmutable::now()->startOfSecond()->addMinutes(5);
    $specs = [];

    foreach (range(1, 250) as $index) {
        $specs[] = [
            'owner_type' => $ownerAType,
            'owner_id' => $ownerAId,
            'property_id' => $propertyA->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ];
    }

    foreach (range(1, 250) as $index) {
        $specs[] = [
            'owner_type' => $ownerAType,
            'owner_id' => $ownerAId,
            'property_id' => $propertyA->id,
            'status' => 'processing',
            'artifact_status' => ReportExportArtifactStatus::Allocated,
            'lease_until' => $leaseUntil,
        ];
    }

    $specs[] = [
        'owner_type' => $ownerAType,
        'owner_id' => $ownerAId,
        'property_id' => $propertyB->id,
        'status' => 'ready',
        'artifact_status' => ReportExportArtifactStatus::Published,
        'lease_until' => null,
    ];
    $specs[] = [
        'owner_type' => $ownerBType,
        'owner_id' => $ownerBId,
        'property_id' => $propertyA->id,
        'status' => 'ready',
        'artifact_status' => ReportExportArtifactStatus::Published,
        'lease_until' => null,
    ];
    $pairs = r4InsertPairs($specs, $ownerAType, $ownerAId);

    try {
        $targetPairs = array_values(array_filter(
            $pairs,
            static fn (array $pair): bool => $pair['property_id'] === $propertyA->id
                && $pair['owner_type'] === $ownerAType
                && $pair['owner_id'] === $ownerAId,
        ));
        $otherPropertyPair = $pairs[500];
        $otherOwnerPair = $pairs[501];
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(InvalidatePropertyExports::class)->invalidate($propertyA->id);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $after = CarbonImmutable::now();

        expect(count($queries))->toBeLessThanOrEqual(6)
            ->and(count($targetPairs))->toBe(500)
            ->and(SignalReportExport::query()->withoutOwnerScope()->where('tracked_property_id', $propertyA->id)->where('owner_type', $ownerAType)->where('owner_id', $ownerAId)->count())->toBe(0)
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($otherPropertyPair['export_id'])->value('status'))->toBe('ready')
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($otherOwnerPair['export_id'])->value('status'))->toBe('ready');

        $artifacts = SignalReportExportArtifact::query()->withoutOwnerScope()
            ->whereIn('id', array_column($targetPairs, 'artifact_id'))->get()->keyBy('id');
        $publishedDue = 0;
        $allocatedDue = 0;

        foreach ($targetPairs as $pair) {
            $artifact = $artifacts[$pair['artifact_id']] ?? null;

            expect($artifact)->not->toBeNull()
                ->and($artifact?->status)->toBe(ReportExportArtifactStatus::CleanupPending)
                ->and($artifact?->retired_at)->not->toBeNull()
                ->and($artifact?->lease_until)->toBeNull()
                ->and($artifact?->cleanup_available_at)->not->toBeNull();

            if ($pair['artifact_status'] === ReportExportArtifactStatus::Published) {
                expect($artifact?->cleanup_available_at?->lessThanOrEqualTo($after->addSecond()))->toBeTrue();
                $publishedDue++;
            } else {
                expect($artifact?->cleanup_available_at?->greaterThanOrEqualTo($leaseUntil->addSeconds(60)))->toBeTrue();
                $allocatedDue++;
            }
        }

        expect($publishedDue)->toBe(250)
            ->and($allocatedDue)->toBe(250)
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($otherPropertyPair['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::Published)
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($otherOwnerPair['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::Published);
    } finally {
        r4DeleteArtifactRows(array_column($pairs, 'artifact_id'));
        DB::table((new SignalReportExport)->getTable())->whereIn('id', [$otherPropertyPair['export_id'], $otherOwnerPair['export_id']])->delete();
    }
});

it('invalidates global owner and owner-disabled exports without cross-property leakage', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $ownerType = $owner->getMorphClass();
    $ownerId = (string) $owner->getKey();
    $leaseUntil = CarbonImmutable::now()->startOfSecond()->addMinutes(5);
    $globalPropertyA = OwnerContext::withOwner(null, fn (): TrackedProperty => $this->engineProperty('R4 global a'));
    $globalPropertyB = OwnerContext::withOwner(null, fn (): TrackedProperty => $this->engineProperty('R4 global b'));
    $globalPairs = r4InsertPairs([
        [
            'owner_type' => null,
            'owner_id' => null,
            'property_id' => $globalPropertyA->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ],
        [
            'owner_type' => null,
            'owner_id' => null,
            'property_id' => $globalPropertyA->id,
            'status' => 'processing',
            'artifact_status' => ReportExportArtifactStatus::Allocated,
            'lease_until' => $leaseUntil,
        ],
        [
            'owner_type' => null,
            'owner_id' => null,
            'property_id' => $globalPropertyB->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ],
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $globalPropertyA->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ],
    ], $ownerType, $ownerId);
    $disabledPairs = [];

    try {
        OwnerContext::withOwner(null, static function () use ($globalPropertyA): void {
            app(InvalidateReportExports::class)->invalidate($globalPropertyA->id);
        });

        expect(SignalReportExport::query()->withoutOwnerScope()->whereKey($globalPairs[0]['export_id'])->exists())->toBeFalse()
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($globalPairs[1]['export_id'])->exists())->toBeFalse()
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($globalPairs[2]['export_id'])->value('status'))->toBe('ready')
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($globalPairs[3]['export_id'])->value('status'))->toBe('ready')
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($globalPairs[0]['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($globalPairs[1]['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($globalPairs[2]['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::Published)
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($globalPairs[3]['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::Published);

        config()->set('signals.owner.enabled', false);
        $disabledPropertyA = $this->engineProperty('R4 disabled a');
        $disabledPropertyB = $this->engineProperty('R4 disabled b');
        $disabledPairs = r4InsertPairs([
            [
                'owner_type' => null,
                'owner_id' => null,
                'property_id' => $disabledPropertyA->id,
                'status' => 'ready',
                'artifact_status' => ReportExportArtifactStatus::Published,
                'lease_until' => null,
            ],
            [
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'property_id' => $disabledPropertyA->id,
                'status' => 'ready',
                'artifact_status' => ReportExportArtifactStatus::Published,
                'lease_until' => null,
            ],
            [
                'owner_type' => null,
                'owner_id' => null,
                'property_id' => $disabledPropertyB->id,
                'status' => 'ready',
                'artifact_status' => ReportExportArtifactStatus::Published,
                'lease_until' => null,
            ],
        ], $ownerType, $ownerId);

        app(InvalidateReportExports::class)->invalidate($disabledPropertyA->id);

        expect(SignalReportExport::query()->withoutOwnerScope()->whereKey($disabledPairs[0]['export_id'])->exists())->toBeFalse()
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($disabledPairs[1]['export_id'])->exists())->toBeFalse()
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($disabledPairs[2]['export_id'])->value('status'))->toBe('ready')
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($disabledPairs[0]['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($disabledPairs[1]['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($disabledPairs[2]['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::Published);
    } finally {
        r4DeleteArtifactRows(array_merge(array_column($globalPairs, 'artifact_id'), array_column($disabledPairs, 'artifact_id')));
    }
});

it('rolls back exports and artifacts atomically when the enclosing transaction fails', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 invalidation rollback');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $leaseUntil = CarbonImmutable::now()->startOfSecond()->addMinutes(5);
    $pairs = r4InsertPairs([
        [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
            'property_id' => $property->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ],
        [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
            'property_id' => $property->id,
            'status' => 'processing',
            'artifact_status' => ReportExportArtifactStatus::Allocated,
            'lease_until' => $leaseUntil,
        ],
    ], $owner->getMorphClass(), (string) $owner->getKey());

    expect(static function () use ($property): void {
        DB::transaction(static function () use ($property): void {
            app(InvalidatePropertyExports::class)->invalidate($property->id);

            throw new RuntimeException('rollback probe');
        });
    })->toThrow(RuntimeException::class, 'rollback probe');

    $exports = SignalReportExport::query()->withoutOwnerScope()
        ->whereIn('id', array_column($pairs, 'export_id'))->get()->keyBy('id');
    $artifacts = SignalReportExportArtifact::query()->withoutOwnerScope()
        ->whereIn('id', array_column($pairs, 'artifact_id'))->get()->keyBy('id');

    expect($exports)->toHaveCount(2)
        ->and($artifacts)->toHaveCount(2);

    foreach ($pairs as $pair) {
        $export = $exports[$pair['export_id']] ?? null;
        $artifact = $artifacts[$pair['artifact_id']] ?? null;

        expect($export)->not->toBeNull()
            ->and($export?->status)->toBe($pair['status'])
            ->and($export?->claim_token)->toBe($pair['claim_token'])
            ->and($export?->lease_until?->timestamp)->toBe($pair['lease_until']?->timestamp)
            ->and($export?->storage_path)->toBe($pair['status'] === 'ready' ? $pair['storage_path'] : null)
            ->and($artifact)->not->toBeNull()
            ->and($artifact?->status)->toBe($pair['artifact_status'])
            ->and($artifact?->lease_until?->timestamp)->toBe($pair['lease_until']?->timestamp)
            ->and($artifact?->retired_at)->toBeNull()
            ->and($artifact?->cleanup_available_at)->toBeNull();
    }
});

it('rejects an unauthorized requester before returning a download closure', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 upfront unauthorized');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => false);
    $fixture = r4ExportFixture($owner, $property->id);

    expect(static fn () => app(ReadReportExport::class)->download($fixture['export']->id, $owner))
        ->toThrow(AuthorizationException::class, 'Report export requester authorization is unavailable.');
});

it('downloads with a non-default requester model when auth provider configuration points elsewhere', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 alternate requester');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $requester = R4AlternateRequester::query()->findOrFail($owner->getKey());
    config()->set('auth.providers.users.model', 'App\\Models\\UnconfiguredR4Requester');
    config()->set('signals.reporting.requester_provider', 'r4-unavailable-provider');
    r4AllowExport();
    $payload = '{"rows":[{"path":"/r4/alternate"}]}';
    $fixture = r4ExportFixture($requester, $property->id, $payload);
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $requester);

    [$output, $error] = r4CaptureDownload($download['stream']);

    expect($error)->toBeNull()
        ->and($output)->toBe($payload);
});

it('fails closed when storage returns a missing or failed stream', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 storage read closed');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $fixture = r4ExportFixture($owner, $property->id);
    $download = app(ReadReportExport::class)->download($fixture['export']->id, $owner);
    $originalDisk = r4InstallReadSpy();

    try {
        $outcomes = [];

        foreach (['null', 'false', 'throw'] as $behavior) {
            R4ExportReadSpyAdapter::$readStreamBehavior = $behavior;
            $outcomes[$behavior] = r4CaptureDownload($download['stream']);
        }
    } finally {
        r4RemoveReadSpy($originalDisk);
    }

    foreach ($outcomes as [$output, $error]) {
        expect($error)->toBeInstanceOf(ModelNotFoundException::class)
            ->and($output)->toBe('');
    }
});

it('fails closed when export storage_path or artifact identity mutates after closure creation', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 storage path mutation');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $exportTable = (new SignalReportExport)->getTable();
    $artifactTable = (new SignalReportExportArtifact)->getTable();

    $fixtureA = r4ExportFixture($owner, $property->id);
    $downloadA = app(ReadReportExport::class)->download($fixtureA['export']->id, $owner);
    $mutatedPath = 'signals/exports/' . $fixtureA['export']->id . '/' . Str::uuid7() . '.enc';
    OwnerFilesystem::put($owner, $mutatedPath, Crypt::encryptString('{"rows":[]}') . "\n");
    DB::table($exportTable)->where('id', $fixtureA['export']->id)->update(['storage_path' => $mutatedPath]);
    [$pathOutput, $pathError] = r4CaptureDownload($downloadA['stream']);

    $fixtureB = r4ExportFixture($owner, $property->id);
    $downloadB = app(ReadReportExport::class)->download($fixtureB['export']->id, $owner);
    DB::table($artifactTable)->where('id', $fixtureB['artifact']->id)->update([
        'id' => (string) Str::uuid7(),
        'claim_token' => (string) Str::uuid7(),
    ]);
    [$artifactOutput, $artifactError] = r4CaptureDownload($downloadB['stream']);

    expect($pathError)->toBeInstanceOf(ModelNotFoundException::class)
        ->and($pathOutput)->toBe('')
        ->and($artifactError)->toBeInstanceOf(ModelNotFoundException::class)
        ->and($artifactOutput)->toBe('');
});

it('downloads and lists exports when owner scoping is disabled and no owner is resolved', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    config()->set('signals.owner.enabled', false);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
    $property = $this->engineProperty('R4 owner disabled no ambient');
    r4AllowExport();
    $payload = '{"rows":[{"path":"/r4/owner-disabled"}],"currency":"MYR"}';
    $fixture = r4ExportFixture($owner, $property->id, $payload);
    $read = app(ReadReportExport::class);
    $recent = $read->recent($owner);
    $download = $read->download($fixture['export']->id, $owner);

    [$output, $error] = r4CaptureDownload($download['stream']);

    expect($recent)->toHaveCount(1)
        ->and($download['format'])->toBe('json')
        ->and($error)->toBeNull()
        ->and($output)->toBe($payload);
});

it('invalidates lease, terminal-status, and artifactless export edge branches without over-retiring', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 invalidation edge branches');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    $ownerType = $owner->getMorphClass();
    $ownerId = (string) $owner->getKey();
    $now = CarbonImmutable::now()->startOfSecond();
    $expiredLease = $now->subMinutes(10);
    $futureLease = $now->addMinutes(5);
    $keepAt = $now->subMinutes(5);
    $pairs = r4InsertPairs([
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'processing',
            'artifact_status' => ReportExportArtifactStatus::Allocated,
            'lease_until' => null,
        ],
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'processing',
            'artifact_status' => ReportExportArtifactStatus::Allocated,
            'lease_until' => $expiredLease,
        ],
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'processing',
            'artifact_status' => ReportExportArtifactStatus::Allocated,
            'lease_until' => $futureLease,
        ],
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ],
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::CleanupPending,
            'lease_until' => null,
        ],
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::CleanupProcessing,
            'lease_until' => null,
        ],
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Deleted,
            'lease_until' => null,
        ],
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'pending',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ],
    ], $ownerType, $ownerId);
    $artifactTable = (new SignalReportExportArtifact)->getTable();
    DB::table($artifactTable)->where('id', $pairs[7]['artifact_id'])->delete();
    DB::table($artifactTable)->where('id', $pairs[4]['artifact_id'])->update([
        'retired_at' => $keepAt,
        'cleanup_available_at' => $keepAt,
        'updated_at' => $keepAt,
    ]);
    $cleanupToken = (string) Str::uuid7();
    DB::table($artifactTable)->where('id', $pairs[5]['artifact_id'])->update([
        'cleanup_token' => $cleanupToken,
        'retired_at' => $keepAt,
        'cleanup_available_at' => $keepAt,
        'updated_at' => $keepAt,
    ]);
    DB::table($artifactTable)->where('id', $pairs[6]['artifact_id'])->update([
        'purged_at' => $keepAt,
        'retired_at' => $keepAt,
        'updated_at' => $keepAt,
    ]);

    try {
        $before = CarbonImmutable::now();
        app(InvalidatePropertyExports::class)->invalidate($property->id);
        $after = CarbonImmutable::now();

        $artifacts = SignalReportExportArtifact::query()->withoutOwnerScope()
            ->whereIn('id', array_column(array_slice($pairs, 0, 7), 'artifact_id'))->get()->keyBy('id');

        expect(SignalReportExport::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(0)
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($pairs[7]['export_id'])->exists())->toBeFalse();

        $nullLease = $artifacts[$pairs[0]['artifact_id']];
        $expiredLeaseArtifact = $artifacts[$pairs[1]['artifact_id']];
        $futureLeaseArtifact = $artifacts[$pairs[2]['artifact_id']];
        $publishedArtifact = $artifacts[$pairs[3]['artifact_id']];

        $beforeTs = $before->getTimestamp();
        $afterTs = $after->getTimestamp();
        $nullLeaseAt = (int) $nullLease->cleanup_available_at?->getTimestamp();
        $expiredLeaseAt = (int) $expiredLeaseArtifact->cleanup_available_at?->getTimestamp();
        $publishedAt = (int) $publishedArtifact->cleanup_available_at?->getTimestamp();

        expect($nullLease->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($nullLease->retired_at)->not->toBeNull()
            ->and($nullLease->lease_until)->toBeNull()
            ->and($nullLeaseAt)->toBeGreaterThanOrEqual($beforeTs + 59)
            ->and($nullLeaseAt)->toBeLessThanOrEqual($afterTs + 61)
            ->and($expiredLeaseArtifact->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($expiredLeaseAt)->toBeGreaterThanOrEqual($beforeTs - 1)
            ->and($expiredLeaseAt)->toBeLessThanOrEqual($afterTs + 1)
            ->and($futureLeaseArtifact->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($futureLeaseArtifact->cleanup_available_at?->toDateTimeString())->toBe($futureLease->addSeconds(60)->toDateTimeString())
            ->and($publishedArtifact->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($publishedAt)->toBeGreaterThanOrEqual($beforeTs - 1)
            ->and($publishedAt)->toBeLessThanOrEqual($afterTs + 1);

        $pendingArtifact = $artifacts[$pairs[4]['artifact_id']];
        $processingArtifact = $artifacts[$pairs[5]['artifact_id']];
        $deletedArtifact = $artifacts[$pairs[6]['artifact_id']];

        expect($pendingArtifact->status)->toBe(ReportExportArtifactStatus::CleanupPending)
            ->and($pendingArtifact->retired_at?->toDateTimeString())->toBe($keepAt->toDateTimeString())
            ->and($pendingArtifact->cleanup_available_at?->toDateTimeString())->toBe($keepAt->toDateTimeString())
            ->and($pendingArtifact->updated_at?->toDateTimeString())->toBe($keepAt->toDateTimeString())
            ->and($processingArtifact->status)->toBe(ReportExportArtifactStatus::CleanupProcessing)
            ->and($processingArtifact->cleanup_token)->toBe($cleanupToken)
            ->and($processingArtifact->updated_at?->toDateTimeString())->toBe($keepAt->toDateTimeString())
            ->and($deletedArtifact->status)->toBe(ReportExportArtifactStatus::Deleted)
            ->and($deletedArtifact->purged_at?->toDateTimeString())->toBe($keepAt->toDateTimeString())
            ->and($deletedArtifact->updated_at?->toDateTimeString())->toBe($keepAt->toDateTimeString());
    } finally {
        r4DeleteArtifactRows(array_column($pairs, 'artifact_id'));
    }
});

it('does not delete global exports when include_global is enabled under a tenant owner', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 include global invalidation');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    config()->set('signals.owner.include_global', true);
    $ownerType = $owner->getMorphClass();
    $ownerId = (string) $owner->getKey();
    $leaseUntil = CarbonImmutable::now()->startOfSecond()->addMinutes(5);
    $pairs = r4InsertPairs([
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ],
        [
            'owner_type' => null,
            'owner_id' => null,
            'property_id' => $property->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ],
        [
            'owner_type' => null,
            'owner_id' => null,
            'property_id' => $property->id,
            'status' => 'processing',
            'artifact_status' => ReportExportArtifactStatus::Allocated,
            'lease_until' => $leaseUntil,
        ],
    ], $ownerType, $ownerId);

    OwnerContext::withOwner($owner, static function () use ($property): void {
        app(InvalidateReportExports::class)->invalidate($property->id);
    });

    expect(SignalReportExport::query()->withoutOwnerScope()->whereKey($pairs[0]['export_id'])->exists())->toBeFalse()
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($pairs[0]['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($pairs[1]['export_id'])->value('status'))->toBe('ready')
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($pairs[1]['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::Published)
        ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($pairs[2]['export_id'])->value('status'))->toBe('processing')
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($pairs[2]['artifact_id'])->value('status'))->toBe(ReportExportArtifactStatus::Allocated)
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($pairs[2]['artifact_id'])->value('lease_until'))->not->toBeNull()
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($pairs[2]['artifact_id'])->value('cleanup_available_at'))->toBeNull()
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($pairs[2]['artifact_id'])->value('retired_at'))->toBeNull();
});

it('invalidates concurrently with export creation and publication without deadlocks or orphaned artifacts', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 concurrent invalidation');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $ownerType = $owner->getMorphClass();
    $ownerId = (string) $owner->getKey();
    $oldPairs = r4InsertPairs([
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ],
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'processing',
            'artifact_status' => ReportExportArtifactStatus::Allocated,
            'lease_until' => CarbonImmutable::now()->startOfSecond()->addMinutes(5),
        ],
    ], $ownerType, $ownerId);

    foreach (range(1, 3) as $index) {
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id,
            'consent_basis' => 'anonymous',
            'event_name' => 'custom.r4concurrent',
            'event_category' => 'engagement',
            'occurred_at' => '2026-10-01T12:00:00Z',
            'path' => '/r4-concurrent/' . $index,
        ]);
    }

    $newExportId = null;

    try {
        $query = new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id, eventNames: ['custom.r4concurrent'], dimensions: ['path']);
        $await = static function (string $path): void {
            $deadline = microtime(true) + 30;

            while (! is_file($path)) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('R4 invalidation race barrier timed out.');
                }

                usleep(1000);
            }
        };

        $results = EngineRace::run([
            'invalidator' => static function (string $dir) use ($property, $await): bool {
                return DB::transaction(static function () use ($dir, $property, $await): bool {
                    app(InvalidateReportExports::class)->invalidate($property->id);
                    file_put_contents($dir . '/r4-invalidated', '1');
                    $await($dir . '/r4-published');

                    return true;
                });
            },
            'publisher' => static function (string $dir) use ($owner, $query, $await): array {
                $await($dir . '/r4-invalidated');
                $exportId = app(RequestReportExport::class)->run($query, 'json', $owner);
                $processed = app(ProcessReportExports::class)->run();
                file_put_contents($dir . '/r4-published', '1');

                return ['export_id' => $exportId, 'processed' => $processed];
            },
        ]);

        expect($results['invalidator'])->toBeTrue()
            ->and($results['publisher']['processed']['ready'])->toBe(1);

        $newExportId = (string) $results['publisher']['export_id'];

        expect(SignalReportExport::query()->withoutOwnerScope()->whereKey($newExportId)->value('status'))->toBe('ready')
            ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $newExportId)->value('status'))->toBe(ReportExportArtifactStatus::Published);

        foreach ($oldPairs as $pair) {
            $retiredStatus = SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($pair['artifact_id'])->value('status');
            $retiredAt = SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($pair['artifact_id'])->value('retired_at');
            expect(SignalReportExport::query()->withoutOwnerScope()->whereKey($pair['export_id'])->exists())->toBeFalse()
                ->and(in_array($retiredStatus, [ReportExportArtifactStatus::CleanupPending, ReportExportArtifactStatus::CleanupProcessing, ReportExportArtifactStatus::Deleted], true))->toBeTrue()
                ->and($retiredAt)->not->toBeNull();
        }

        $exportTable = (new SignalReportExport)->getTable();
        $artifactTable = (new SignalReportExportArtifact)->getTable();
        $orphanedPublished = SignalReportExportArtifact::query()->withoutOwnerScope()
            ->where('owner_type', $owner->getMorphClass())
            ->where('owner_id', (string) $owner->getKey())
            ->where('status', ReportExportArtifactStatus::Published->value)
            ->whereNotExists(static function ($sub) use ($exportTable, $artifactTable): void {
                $sub->selectRaw('1')->from($exportTable)->whereColumn($exportTable . '.id', $artifactTable . '.export_id');
            })->count();

        expect($orphanedPublished)->toBe(0);
    } finally {
        r4DeleteArtifactRows(array_column($oldPairs, 'artifact_id'));

        if ($newExportId !== null) {
            $exportTable = (new SignalReportExport)->getTable();
            $artifactTable = (new SignalReportExportArtifact)->getTable();
            DB::table($artifactTable)->where('export_id', $newExportId)->delete();
            DB::table($exportTable)->where('id', $newExportId)->delete();
        }
    }
});

it('retires an artifact published while invalidation waits on a locked export', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('R4 mvcc stale snapshot');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    r4AllowExport();
    $ownerType = $owner->getMorphClass();
    $ownerId = (string) $owner->getKey();

    foreach (range(1, 3) as $index) {
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id,
            'consent_basis' => 'anonymous',
            'event_name' => 'custom.r4mvcc',
            'event_category' => 'engagement',
            'occurred_at' => '2026-10-01T12:00:00Z',
            'path' => '/r4-mvcc/' . $index,
        ]);
    }

    $pairs = r4InsertPairs([
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'ready',
            'artifact_status' => ReportExportArtifactStatus::Published,
            'lease_until' => null,
        ],
        [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'property_id' => $property->id,
            'status' => 'pending',
            'artifact_status' => ReportExportArtifactStatus::Allocated,
            'lease_until' => null,
        ],
    ], $ownerType, $ownerId);
    $exportIds = array_column($pairs, 'export_id');
    sort($exportIds);
    [$e0Id, $e1Id] = $exportIds;
    $e1Pair = array_values(array_filter($pairs, static fn (array $pair): bool => $pair['export_id'] === $e1Id))[0];
    DB::table((new SignalReportExportArtifact)->getTable())->where('id', $e1Pair['artifact_id'])->delete();
    $artifactId1 = null;
    $storagePath1 = null;

    try {
        $await = static function (string $path): void {
            $deadline = microtime(true) + 30;

            while (! is_file($path)) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('R4 mvcc race barrier timed out.');
                }

                usleep(1000);
            }
        };

        $results = EngineRace::run([
            'blocker' => static function (string $dir) use ($e0Id, $await): bool {
                return DB::transaction(static function () use ($dir, $e0Id, $await): bool {
                    DB::connection()->selectOne('SELECT id FROM ' . (new SignalReportExport)->getTable() . ' WHERE id = ? FOR UPDATE', [$e0Id]);
                    EngineRace::publishDatabasePid($dir . '/blocker.pid');
                    file_put_contents($dir . '/e0-locked', '1');
                    EngineRace::awaitBlockedPeer($dir . '/invalidator.pid');
                    $await($dir . '/published');

                    return true;
                });
            },
            'invalidator' => static function (string $dir) use ($property, $await): bool {
                $await($dir . '/e0-locked');
                EngineRace::publishDatabasePid($dir . '/invalidator.pid');
                app(InvalidateReportExports::class)->invalidate($property->id);

                return true;
            },
            'worker' => static function (string $dir) use ($e1Id, $await): array {
                $await($dir . '/e0-locked');
                $invalidatorPid = (int) EngineRace::awaitMarker($dir . '/invalidator.pid');
                $deadline = microtime(true) + 30;

                while (true) {
                    $waiting = (bool) DB::connection()->scalar("SELECT EXISTS(SELECT 1 FROM pg_stat_activity WHERE pid = ? AND wait_event_type = 'Lock')", [$invalidatorPid]);

                    if ($waiting) {
                        break;
                    }

                    if (microtime(true) > $deadline) {
                        throw new RuntimeException('R4 mvcc invalidator never blocked.');
                    }

                    usleep(1000);
                }

                app(ProcessReportExports::class)->run(1);
                $artifact = SignalReportExportArtifact::query()->withoutOwnerScope()->where('export_id', $e1Id)->sole();

                file_put_contents($dir . '/published', '1');

                return ['artifact_id' => (string) $artifact->id, 'storage_path' => $artifact->storage_path, 'status' => $artifact->status->value];
            },
        ]);

        $artifactId1 = (string) $results['worker']['artifact_id'];
        $storagePath1 = (string) $results['worker']['storage_path'];

        $retiredStatus = SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifactId1)->value('status');
        $retiredAt = SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifactId1)->value('retired_at');

        expect($results['blocker'])->toBeTrue()
            ->and($results['invalidator'])->toBeTrue()
            ->and($results['worker']['status'])->toBe(ReportExportArtifactStatus::Published->value)
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($e0Id)->exists())->toBeFalse()
            ->and(SignalReportExport::query()->withoutOwnerScope()->whereKey($e1Id)->exists())->toBeFalse()
            ->and(in_array($retiredStatus, [ReportExportArtifactStatus::CleanupPending, ReportExportArtifactStatus::CleanupProcessing, ReportExportArtifactStatus::Deleted], true))->toBeTrue()
            ->and($retiredAt)->not->toBeNull();

        for ($pass = 0; $pass < 25; $pass++) {
            if (SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifactId1)->value('status') === ReportExportArtifactStatus::Deleted) {
                break;
            }

            app(CleanupReportExportArtifacts::class)->run(50);
        }

        expect(SignalReportExportArtifact::query()->withoutOwnerScope()->whereKey($artifactId1)->value('status'))->toBe(ReportExportArtifactStatus::Deleted)
            ->and(OwnerFilesystem::exists($owner, $storagePath1))->toBeFalse();
    } finally {
        if ($artifactId1 !== null) {
            r4DeleteArtifactRows([$artifactId1]);
        }

        DB::table((new SignalReportExportArtifact)->getTable())->where('export_id', $e1Id)->delete();
        DB::table((new SignalReportExport)->getTable())->whereIn('id', [$e0Id, $e1Id])->delete();
        r4DeleteArtifactRows(array_column($pairs, 'artifact_id'));
    }
});
