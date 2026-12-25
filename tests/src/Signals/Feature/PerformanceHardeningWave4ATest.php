<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTransactionTestCase;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadIngestionHealth;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\CleanupReportExportArtifacts;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportExports;
use AIArmada\Signals\Features\Reporting\Actions\PruneDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\RequestReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

uses(SignalsTransactionTestCase::class);

function w4aExport(Model $requester, string $propertyId, string $format): string
{
    return app(RequestReportExport::class)->run(
        new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $propertyId, eventNames: ['custom.export'], dimensions: ['path']),
        $format,
        $requester,
    );
}

function w4aSeedEvents(string $propertyId): void
{
    foreach (range(1, 3) as $index) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $propertyId,
            'event_name' => 'custom.export',
            'event_category' => 'engagement',
            'occurred_at' => '2026-10-01T12:00:00Z',
            'path' => '/catalog/' . $index,
        ]);
    }
}

it('fences a stale export worker whose lease was stolen and cleans its artifact durably', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Stale', 'slug' => 'w4a-stale', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();
    w4aSeedEvents($property->id);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    $exportId = w4aExport($user, $property->id, 'json');

    $real = app(AnalyticsRead::class);
    $fake = new class($real, $exportId) implements AnalyticsRead
    {
        public bool $interleaved = false;

        public ?string $stolenToken = null;

        public ?string $winnerToken = null;

        public function __construct(private AnalyticsRead $real, private string $exportId) {}

        public function query(AnalyticsQuery $specification): array
        {
            return $this->real->query($specification);
        }

        public function queryForExport(AnalyticsQuery $specification): array
        {
            if (! $this->interleaved) {
                $this->interleaved = true;
                $this->stolenToken = (string) SignalReportExport::query()->whereKey($this->exportId)->value('claim_token');
                $this->winnerToken = (string) Str::uuid7();
                $ownerType = SignalReportExport::query()->whereKey($this->exportId)->value('owner_type');
                $ownerId = SignalReportExport::query()->whereKey($this->exportId)->value('owner_id');
                $attempts = (int) SignalReportExport::query()->whereKey($this->exportId)->value('attempts');
                $winnerPath = 'signals/exports/' . $this->exportId . '/' . $this->winnerToken . '.enc';
                SignalReportExport::query()->whereKey($this->exportId)->update([
                    'status' => 'processing',
                    'claim_token' => $this->winnerToken,
                    'lease_until' => CarbonImmutable::now()->addMinutes(5),
                    'attempts' => $attempts + 1,
                ]);
                SignalReportExportArtifact::query()->create([
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId === null ? null : (string) $ownerId,
                    'export_id' => $this->exportId,
                    'claim_token' => $this->winnerToken,
                    'storage_path' => $winnerPath,
                    'status' => ReportExportArtifactStatus::Published,
                    'content_bytes' => 123,
                ]);
                OwnerFilesystem::put(OwnerContext::resolve(), $winnerPath, 'winner-bytes');
                SignalReportExport::query()->whereKey($this->exportId)->update([
                    'status' => 'ready',
                    'storage_path' => $winnerPath,
                    'row_count' => 3,
                    'content_bytes' => 123,
                    'failure_code' => null,
                    'lease_until' => null,
                ]);
            }

            return $this->real->queryForExport($specification);
        }
    };
    app()->instance(AnalyticsRead::class, $fake);

    $counts = app(ProcessReportExports::class)->run(1);

    expect($counts['ready'])->toBe(0);

    $record = SignalReportExport::query()->findOrFail($exportId);
    $owner = OwnerContext::resolve();
    $staleArtifact = SignalReportExportArtifact::query()->where('export_id', $exportId)->where('claim_token', $fake->stolenToken)->first();
    $winnerArtifact = SignalReportExportArtifact::query()->where('export_id', $exportId)->where('claim_token', $fake->winnerToken)->first();

    expect($staleArtifact?->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and($staleArtifact?->writer_terminated_at)->not->toBeNull()
        ->and($staleArtifact?->write_started_at)->toBeNull()
        ->and(OwnerFilesystem::exists($owner, 'signals/exports/' . $exportId . '/' . $fake->stolenToken . '.enc'))->toBeFalse()
        ->and($winnerArtifact?->status)->toBe(ReportExportArtifactStatus::Published)
        ->and($record->status)->toBe('ready')
        ->and($record->claim_token)->toBe($fake->winnerToken)
        ->and($record->storage_path)->toBe('signals/exports/' . $exportId . '/' . $fake->winnerToken . '.enc')
        ->and(OwnerFilesystem::exists($owner, (string) $record->storage_path))->toBeTrue();

    $cleanupResult = app(CleanupReportExportArtifacts::class)->run();
    $staleAfterCleanup = SignalReportExportArtifact::query()->where('export_id', $exportId)->where('claim_token', $fake->stolenToken)->first();
    $winnerAfterCleanup = SignalReportExportArtifact::query()->where('export_id', $exportId)->where('claim_token', $fake->winnerToken)->first();
    $recordAfterCleanup = SignalReportExport::query()->findOrFail($exportId);

    expect($cleanupResult['claimed'])->toBeGreaterThanOrEqual(1)
        ->and($staleAfterCleanup?->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and($staleAfterCleanup?->retired_at)->not->toBeNull()
        ->and($staleAfterCleanup?->writer_terminated_at)->not->toBeNull()
        ->and($staleAfterCleanup?->purged_at)->not->toBeNull()
        ->and($recordAfterCleanup->status)->toBe('ready')
        ->and($fake->stolenToken)->not->toBeNull()
        ->and($recordAfterCleanup->claim_token)->toBe($fake->winnerToken)
        ->and($recordAfterCleanup->claim_token)->not->toBe($fake->stolenToken)
        ->and($recordAfterCleanup->storage_path)->toBe('signals/exports/' . $exportId . '/' . $recordAfterCleanup->claim_token . '.enc')
        ->and($winnerAfterCleanup?->status)->toBe(ReportExportArtifactStatus::Published)
        ->and(OwnerFilesystem::exists($owner, 'signals/exports/' . $exportId . '/' . $fake->stolenToken . '.enc'))->toBeFalse()
        ->and(OwnerFilesystem::exists($owner, (string) $recordAfterCleanup->storage_path))->toBeTrue();

    $lateUpdate = SignalReportExport::query()->forOwner()->whereKey($exportId)
        ->where('status', 'processing')->where('claim_token', $fake->stolenToken)->whereNull('invalidated_at')
        ->where('expires_at', '>', CarbonImmutable::now())
        ->update(['status' => 'ready', 'storage_path' => 'signals/exports/' . $exportId . '/' . $fake->stolenToken . '.enc']);

    expect($lateUpdate)->toBe(0)
        ->and(SignalReportExport::query()->whereKey($exportId)->value('storage_path'))->toBe($record->storage_path);
});

it('deletes processing exports on subject erasure so late publication cannot land', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Erase', 'slug' => 'w4a-erase', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();
    config()->set('signals.http.exports_enabled', true);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    app(ManageSignalConsent::class)->grant($property->id, 'w4a-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $exportId = w4aExport($user, $property->id, 'json');
    $token = (string) Str::uuid7();
    SignalReportExport::query()->whereKey($exportId)->update([
        'status' => 'processing', 'claim_token' => $token,
        'lease_until' => CarbonImmutable::now()->addMinutes(5),
        'storage_path' => 'signals/exports/' . $exportId . '/' . $token . '.enc',
    ]);
    $owner = OwnerContext::resolve();
    OwnerFilesystem::put($owner, 'signals/exports/' . $exportId . '/' . $token . '.enc', 'partial-worker-file');

    expect(OwnerFilesystem::exists($owner, 'signals/exports/' . $exportId . '/' . $token . '.enc'))->toBeTrue();

    app(ManageSignalSubject::class)->delete($property->id, 'w4a-subject');

    $lateUpdate = SignalReportExport::query()->whereKey($exportId)
        ->where('status', 'processing')->where('claim_token', $token)->whereNull('invalidated_at')
        ->update(['status' => 'ready']);

    $this->actingAs($user)->getJson('/api/signals/analytics/exports/' . $exportId . '/download')->assertNotFound();

    expect(SignalReportExport::query()->whereKey($exportId)->exists())->toBeFalse()
        ->and($lateUpdate)->toBe(0);
});

it('rejects publishing an export whose lease expired and retires its artifact for durable cleanup', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Lease Expiry', 'slug' => 'w4a-lease-expiry', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();
    w4aSeedEvents($property->id);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    $exportId = w4aExport($user, $property->id, 'json');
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
            $this->token = (string) SignalReportExport::query()->forOwner()->whereKey($this->exportId)->value('claim_token');
            SignalReportExport::query()->forOwner()->whereKey($this->exportId)->update(['lease_until' => CarbonImmutable::now()->subMinute()]);

            return $this->real->queryForExport($specification);
        }
    };
    app()->instance(AnalyticsRead::class, $fake);

    $counts = app(ProcessReportExports::class)->run(1);
    $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
    $owner = OwnerContext::resolve();

    $reservedArtifact = SignalReportExportArtifact::query()->where('export_id', $exportId)->where('claim_token', $fake->token)->first();

    expect($counts['ready'])->toBe(0)
        ->and($fake->token)->not->toBeNull()
        ->and($record->status)->toBe('processing')
        ->and($record->storage_path)->toBeNull()
        ->and(OwnerFilesystem::exists($owner, 'signals/exports/' . $exportId . '/' . $fake->token . '.enc'))->toBeFalse()
        ->and($reservedArtifact?->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and($reservedArtifact?->writer_terminated_at)->not->toBeNull()
        ->and($reservedArtifact?->write_started_at)->toBeNull();

    $cleanupResult = app(CleanupReportExportArtifacts::class)->run();
    $retiredArtifact = SignalReportExportArtifact::query()->where('export_id', $exportId)->where('claim_token', $fake->token)->first();

    expect($cleanupResult['claimed'])->toBeGreaterThanOrEqual(1)
        ->and($cleanupResult['already_absent'] + $cleanupResult['deleted'])->toBeGreaterThanOrEqual(1)
        ->and($retiredArtifact?->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and($retiredArtifact?->retired_at)->not->toBeNull()
        ->and($retiredArtifact?->writer_terminated_at)->not->toBeNull()
        ->and($retiredArtifact?->purged_at)->not->toBeNull()
        ->and(OwnerFilesystem::exists($owner, 'signals/exports/' . $exportId . '/' . $fake->token . '.enc'))->toBeFalse();
});

it('streams encrypted csv and json downloads and enforces requester and expiry', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Stream', 'slug' => 'w4a-stream', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();
    config()->set('signals.http.exports_enabled', true);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    w4aSeedEvents($property->id);
    $csvId = w4aExport($user, $property->id, 'csv');
    $jsonId = w4aExport($user, $property->id, 'json');
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(2);

    $csv = $this->actingAs($user)->get('/api/signals/analytics/exports/' . $csvId . '/download')->assertOk()->streamedContent();
    expect($csv)->toStartWith('"path","value"')
        ->and($csv)->toContain('/catalog/1')
        ->and($csv)->toContain('/catalog/3');

    $json = $this->actingAs($user)->get('/api/signals/analytics/exports/' . $jsonId . '/download')->assertOk()->streamedContent();
    $decoded = json_decode($json, true);
    expect($decoded['truncated'])->toBeFalse()
        ->and($decoded['rows'])->toHaveCount(3);

    $record = SignalReportExport::query()->findOrFail($csvId);
    $owner = OwnerContext::resolve();
    $stored = (string) OwnerFilesystem::get($owner, (string) $record->storage_path);
    expect($stored)->not->toContain('/catalog/');

    $other = User::query()->create(['name' => 'W4A Other', 'email' => 'w4a-other@example.test', 'password' => 'secret']);
    $this->actingAs($other)->getJson('/api/signals/analytics/exports/' . $csvId . '/download')->assertNotFound();

    $this->actingAs($user);
    SignalReportExport::query()->whereKey($csvId)->update(['expires_at' => CarbonImmutable::now()->subSecond()]);
    $this->getJson('/api/signals/analytics/exports/' . $csvId . '/download')->assertNotFound();
});

it('reconciles set-based daily and hourly actor rebuilds across a multi-day range', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Actors', 'slug' => 'w4a-actors', 'timezone' => 'Asia/Kuala_Lumpur', 'currency' => 'MYR']);
    $identityOne = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'anonymous_id' => 'w4a-one']);
    $identityTwo = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'anonymous_id' => 'w4a-two']);
    $hour = CarbonImmutable::parse('2026-03-10T17:30:00Z');
    $session = SignalSession::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id, 'session_identifier' => 'w4a-session', 'started_at' => $hour,
    ]);
    $sessionId = $session->id;

    $event = static function (array $attributes) use ($property, $hour): void {
        SignalEvent::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'occurred_at' => $hour, ...$attributes]);
    };
    $event(['event_name' => 'page_view', 'event_category' => 'page_view', 'signal_identity_id' => $identityOne->id]);
    $event(['event_name' => 'custom.convert', 'event_category' => 'conversion', 'signal_identity_id' => $identityOne->id]);
    $event(['event_name' => 'page_view', 'event_category' => 'page_view', 'signal_identity_id' => $identityTwo->id]);
    $event(['event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'conversion', 'signal_identity_id' => $identityTwo->id]);
    $event(['event_name' => 'page_view', 'event_category' => 'page_view', 'signal_session_id' => $sessionId]);
    $event(['event_name' => 'page_view', 'event_category' => 'page_view']);
    $event(['event_name' => 'page_view', 'event_category' => 'page_view', 'signal_identity_id' => $identityOne->id, 'occurred_at' => CarbonImmutable::parse('2026-03-11T17:30:00Z')]);

    $aggregator = app(AggregateDailyMetrics::class);
    $daily = $aggregator->aggregateForDate(CarbonImmutable::parse('2026-03-11'), $property->id);
    $hourly = $aggregator->aggregateForHour(CarbonImmutable::parse('2026-03-10T17:00:00Z'), $property->id);

    expect($daily->unique_identities)->toBe(2)
        ->and($daily->unique_visitors)->toBe(4)
        ->and($daily->converted_visitors)->toBe(1)
        ->and($daily->unlinked_visitors)->toBe(1)
        ->and($daily->events)->toBe(5)
        ->and($hourly->unique_identities)->toBe(2)
        ->and($hourly->unique_visitors)->toBe(4)
        ->and($hourly->converted_visitors)->toBe(1);

    $dailyActors = SignalDailyActor::query()->where('tracked_property_id', $property->id)->get()->keyBy('actor_id');
    $hourlyActors = SignalHourlyActor::query()->where('tracked_property_id', $property->id)->get()->keyBy('actor_id');

    expect($dailyActors)->toHaveCount(3)
        ->and($dailyActors->get($identityOne->id)->converted)->toBeTrue()
        ->and($dailyActors->get($identityOne->id)->actor_kind)->toBe('identity')
        ->and($dailyActors->get($identityTwo->id)->converted)->toBeFalse()
        ->and($dailyActors->get($sessionId)->converted)->toBeFalse()
        ->and($dailyActors->get($sessionId)->actor_kind)->toBe('session')
        ->and($hourlyActors)->toHaveCount(3)
        ->and($hourlyActors->get($identityOne->id)->converted)->toBeTrue()
        ->and($hourlyActors->get($identityTwo->id)->converted)->toBeFalse();

    $aggregator->aggregateRange(CarbonImmutable::parse('2026-03-11'), CarbonImmutable::parse('2026-03-12'));

    $dayTwo = SignalDailyMetric::query()->where('tracked_property_id', $property->id)->where('date', '2026-03-12')->firstOrFail();

    expect(SignalDailyMetric::query()->where('tracked_property_id', $property->id)->where('date', '2026-03-11')->firstOrFail()->unique_visitors)->toBe(4)
        ->and($dayTwo->unique_identities)->toBe(1)
        ->and($dayTwo->unique_visitors)->toBe(1)
        ->and($dayTwo->converted_visitors)->toBe(0)
        ->and(SignalDailyActor::query()->where('tracked_property_id', $property->id)->where('date', '2026-03-11')->count())->toBe(3)
        ->and(SignalDailyActor::query()->where('tracked_property_id', $property->id)->where('date', '2026-03-12')->count())->toBe(1);
});

it('accounts encrypted export bytes using exact UTF-8 byte lengths', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A UTF8', 'slug' => 'w4a-utf8', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();
    config()->set('signals.http.exports_enabled', true);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    $path = '/katalog/كافتيريا-咖啡馆-🚀';
    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'custom.export',
        'event_category' => 'engagement',
        'occurred_at' => '2026-10-01T12:00:00Z',
        'path' => $path,
    ]);
    $exportId = w4aExport($user, $property->id, 'csv');
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);

    $decrypted = $this->actingAs($user)->get('/api/signals/analytics/exports/' . $exportId . '/download')->assertOk()->streamedContent();
    $record = SignalReportExport::query()->findOrFail($exportId);
    $owner = OwnerContext::resolve();
    $stored = (string) OwnerFilesystem::get($owner, (string) $record->storage_path);
    $lines = array_values(array_filter(explode("\n", $stored), static fn (string $line): bool => $line !== ''));
    $reassembled = implode('', array_map(static fn (string $line): string => Crypt::decryptString($line), $lines));

    $decryptedBytes = mb_strlen($decrypted, '8bit');

    expect($decrypted)->toBe($reassembled)
        ->and($decrypted)->toContain($path)
        ->and($record->content_bytes)->toBe($decryptedBytes)
        ->and($record->content_bytes)->toBeGreaterThan(mb_strlen($decrypted));
});

it('reconciles daily actors across DST spring-forward and fall-back boundaries', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A DST', 'slug' => 'w4a-dst', 'timezone' => 'America/New_York', 'currency' => 'MYR']);
    $springEarly = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'anonymous_id' => 'w4a-dst-spring-early']);
    $springLate = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'anonymous_id' => 'w4a-dst-spring-late']);
    $fallEarly = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'anonymous_id' => 'w4a-dst-fall-early']);
    $fallLate = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'anonymous_id' => 'w4a-dst-fall-late']);

    foreach ([
        ['2026-03-09T03:30:00Z', $springEarly->id],
        ['2026-03-09T04:15:00Z', $springLate->id],
        ['2026-11-02T04:30:00Z', $fallEarly->id],
        ['2026-11-02T05:15:00Z', $fallLate->id],
    ] as [$occurredAt, $identityId]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'occurred_at' => $occurredAt,
            'signal_identity_id' => $identityId,
        ]);
    }

    $aggregator = app(AggregateDailyMetrics::class);

    foreach ([
        ['2026-03-08', $springEarly->id],
        ['2026-03-09', $springLate->id],
        ['2026-11-01', $fallEarly->id],
        ['2026-11-02', $fallLate->id],
    ] as [$date, $expectedActorId]) {
        $metric = $aggregator->aggregateForDate(CarbonImmutable::parse($date), $property->id);
        $actors = SignalDailyActor::query()->where('tracked_property_id', $property->id)->where('date', $date)->get();

        expect($metric->unique_identities)->toBe(1)
            ->and($metric->unique_visitors)->toBe(1)
            ->and($actors)->toHaveCount(1)
            ->and($actors->sole()->actor_id)->toBe($expectedActorId);
    }
});

it('reads ingestion health with bounded receipt aggregates and windowed max processing seconds', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Health', 'slug' => 'w4a-health', 'currency' => 'MYR']);
    $base = CarbonImmutable::now();

    $createReceipt = static function (array $attributes) use ($property, $base): SignalInbox {
        return SignalInbox::query()->create([
            'tracked_property_id' => $property->id,
            'consent_id' => (string) Str::uuid7(),
            'consent_revision' => 'rev',
            'ingestion_source' => 'browser',
            'idempotency_key' => (string) Str::uuid7(),
            'payload' => [],
            'status' => 'pending',
            'available_at' => $base,
            'occurred_at' => $base,
            ...$attributes,
        ]);
    };

    $slow = $createReceipt(['status' => 'processed', 'processed_at' => $base->subSeconds(30)]);
    $fast = $createReceipt(['status' => 'processed', 'processed_at' => $base->subSeconds(10)]);
    $pending = $createReceipt([]);
    DB::table('signal_inbox')->where('id', $slow->id)->update(['created_at' => $base->subSeconds(120)]);
    DB::table('signal_inbox')->where('id', $fast->id)->update(['created_at' => $base->subSeconds(20)]);
    DB::table('signal_inbox')->where('id', $pending->id)->update(['created_at' => $base->subSeconds(5)]);
    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'occurred_at' => $base,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $snapshot = app(ReadIngestionHealth::class)->snapshot($property->id);
    $queries = array_values(array_filter(
        DB::getQueryLog(),
        static fn (array $entry): bool => str_contains((string) $entry['query'], 'signal_inbox') || str_contains((string) $entry['query'], 'signal_events'),
    ));
    DB::disableQueryLog();

    expect($snapshot['max_processing_seconds_24h'])->toBe(90.0)
        ->and($snapshot['processed_24h'])->toBe(2)
        ->and($snapshot['pending'])->toBe(1)
        ->and($snapshot['quarantined'])->toBe(0)
        ->and($snapshot['retained_events_count'])->toBe(1)
        ->and($queries)->toHaveCount(5);
});

it('prunes raw telemetry using the indexed inbox occurred_at column and timestamp-ordered batches', function (): void {
    $old = CarbonImmutable::now()->subDays(400);
    $blocked = TrackedProperty::query()->create(['name' => 'W4A Blocked', 'slug' => 'w4a-blocked']);
    $blockedEvent = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $blocked->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'occurred_at' => $old,
    ]);
    SignalInbox::query()->create([
        'tracked_property_id' => $blocked->id, 'consent_id' => (string) Str::uuid7(), 'consent_revision' => 'rev',
        'ingestion_source' => 'browser', 'idempotency_key' => 'w4a-blocked-1', 'payload' => ['occurred_at' => CarbonImmutable::now()->toIso8601String()],
        'status' => 'pending', 'available_at' => CarbonImmutable::now(), 'occurred_at' => $old,
    ]);
    $clear = TrackedProperty::query()->create(['name' => 'W4A Clear', 'slug' => 'w4a-clear']);
    $clearEvent = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $clear->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'occurred_at' => $old,
    ]);
    SignalInbox::query()->create([
        'tracked_property_id' => $clear->id, 'consent_id' => (string) Str::uuid7(), 'consent_revision' => 'rev',
        'ingestion_source' => 'browser', 'idempotency_key' => 'w4a-clear-1', 'payload' => ['occurred_at' => $old->toIso8601String()],
        'status' => 'pending', 'available_at' => CarbonImmutable::now(), 'occurred_at' => CarbonImmutable::now(),
    ]);

    app(PruneSignalTelemetry::class)->run(500);

    expect(SignalEvent::query()->whereKey($blockedEvent->id)->exists())->toBeTrue()
        ->and(SignalEvent::query()->whereKey($clearEvent->id)->exists())->toBeFalse()
        ->and(SignalInbox::query()->where('tracked_property_id', $blocked->id)->firstOrFail()->occurred_at?->toIso8601String())->toStartWith($old->toDateString());

    $rollupProperty = TrackedProperty::query()->create(['name' => 'W4A Rollup Order', 'slug' => 'w4a-rollup-order']);

    foreach (['2020-01-03', '2020-01-01', '2020-01-02'] as $date) {
        SignalDailyMetric::query()->create(['tracked_property_id' => $rollupProperty->id, 'date' => $date]);
    }

    app(PruneDailyMetrics::class)->prune($rollupProperty->id, CarbonImmutable::parse('2026-01-01T00:00:00Z'), 2);

    expect(SignalDailyMetric::query()->where('tracked_property_id', $rollupProperty->id)->pluck('date')->map(static fn (mixed $date): string => CarbonImmutable::parse((string) $date)->toDateString())->all())->toBe(['2020-01-03']);
});

it('advances raw_pruned_before monotonically for eligible batches and never when pending work blocks the boundary', function (): void {
    $old = CarbonImmutable::parse('2024-01-10 12:00:00', 'UTC');
    $inboxBlocked = TrackedProperty::query()->create(['name' => 'W4A Inbox Blocked', 'slug' => 'w4a-inbox-blocked']);
    $inboxBlockedEvent = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $inboxBlocked->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'occurred_at' => $old,
    ]);
    SignalInbox::query()->create([
        'tracked_property_id' => $inboxBlocked->id, 'consent_id' => (string) Str::uuid7(), 'consent_revision' => 'rev',
        'ingestion_source' => 'browser', 'idempotency_key' => 'w4a-inbox-blocked-1', 'payload' => ['occurred_at' => $old->toIso8601String()],
        'status' => 'pending', 'available_at' => CarbonImmutable::now(), 'occurred_at' => $old,
    ]);
    $projectionBlocked = TrackedProperty::query()->create(['name' => 'W4A Projection Blocked', 'slug' => 'w4a-projection-blocked']);
    $projectionBlockedEvent = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $projectionBlocked->id, 'event_name' => 'page_view', 'event_category' => 'page_view', 'occurred_at' => $old,
    ]);
    SignalProjectionWork::query()->create([
        'tracked_property_id' => $projectionBlocked->id, 'occurred_at' => $old, 'work_kind' => SignalProjectionWork::KIND_EVENT,
    ]);
    $clear = TrackedProperty::query()->create(['name' => 'W4A Monotonic Clear', 'slug' => 'w4a-monotonic-clear', 'currency' => 'MYR']);

    foreach (range(0, 2) as $offset) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $clear->id, 'event_name' => 'page_view', 'event_category' => 'page_view',
            'occurred_at' => $old->addDays($offset),
        ]);
    }

    $recentEvent = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $clear->id, 'event_name' => 'page_view', 'event_category' => 'page_view',
        'occurred_at' => CarbonImmutable::now()->subDays(10),
    ]);
    $prune = app(PruneSignalTelemetry::class);

    expect($prune->run(2)['total'])->toBe(3)
        ->and(SignalEvent::query()->whereKey($inboxBlockedEvent->id)->exists())->toBeTrue()
        ->and($inboxBlocked->fresh()->raw_pruned_before)->toBeNull()
        ->and(SignalEvent::query()->whereKey($projectionBlockedEvent->id)->exists())->toBeTrue()
        ->and($projectionBlocked->fresh()->raw_pruned_before)->toBeNull()
        ->and($clear->events()->count())->toBe(1);

    $firstWatermark = $clear->fresh()->raw_pruned_before;
    expect($firstWatermark)->not->toBeNull()
        ->and($prune->run(2)['total'])->toBe(0)
        ->and($clear->events()->count())->toBe(1)
        ->and(SignalEvent::query()->whereKey($recentEvent->id)->exists())->toBeTrue();

    $secondWatermark = $clear->fresh()->raw_pruned_before;
    expect($secondWatermark)->not->toBeNull()
        ->and($secondWatermark->greaterThanOrEqualTo($firstWatermark))->toBeTrue()
        ->and($prune->run(2)['total'])->toBe(0)
        ->and($clear->fresh()->raw_pruned_before?->toIso8601String())->toBe($secondWatermark->toIso8601String());
});

it('keeps the export row and encrypted file when consent withdrawal rolls back', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Rollback', 'slug' => 'w4a-rollback', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();
    config()->set('signals.http.exports_enabled', true);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    app(ManageSignalConsent::class)->grant($property->id, 'w4a-rollback-subject', ['analytics'], CarbonImmutable::now()->addDay());
    w4aSeedEvents($property->id);
    $exportId = w4aExport($user, $property->id, 'json');
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);

    $record = SignalReportExport::query()->findOrFail($exportId);
    $owner = OwnerContext::resolve();
    $storagePath = (string) $record->storage_path;
    expect(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();

    expect(static fn () => DB::transaction(static function () use ($property): void {
        app(ManageSignalConsent::class)->withdraw($property->id, 'w4a-rollback-subject');

        throw new RuntimeException('rollback probe');
    }))->toThrow(RuntimeException::class, 'rollback probe');

    expect(SignalReportExport::query()->whereKey($exportId)->exists())->toBeTrue()
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();

    $download = $this->actingAs($user)->get('/api/signals/analytics/exports/' . $exportId . '/download')->assertOk()->streamedContent();
    expect(json_decode($download, true)['rows'])->toHaveCount(3);
});

it('blocks downloads after withdrawal removes the export record', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Leftover', 'slug' => 'w4a-leftover', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();
    config()->set('signals.http.exports_enabled', true);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    app(ManageSignalConsent::class)->grant($property->id, 'w4a-leftover-subject', ['analytics'], CarbonImmutable::now()->addDay());
    w4aSeedEvents($property->id);
    $exportId = w4aExport($user, $property->id, 'json');
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);

    app(ManageSignalConsent::class)->withdraw($property->id, 'w4a-leftover-subject');

    expect(SignalReportExport::query()->whereKey($exportId)->exists())->toBeFalse();

    $this->actingAs($user)->getJson('/api/signals/analytics/exports/' . $exportId . '/download')->assertNotFound();
});

it('rejects signal_inbox rows without occurred_at', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Null Occurred', 'slug' => 'w4a-null-occurred']);

    try {
        DB::transaction(static function () use ($property): void {
            SignalInbox::query()->create([
                'tracked_property_id' => $property->id,
                'consent_id' => (string) Str::uuid7(),
                'consent_revision' => 'rev',
                'ingestion_source' => 'browser',
                'idempotency_key' => 'w4a-null-occurred-1',
                'payload' => [],
                'status' => 'pending',
                'available_at' => CarbonImmutable::now(),
            ]);
        });
        $this->fail('Expected QueryException for null occurred_at.');
    } catch (QueryException $e) {
        expect((string) $e->getPrevious()?->getCode())->toBe('23502')
            ->and($e->getMessage())->toContain('occurred_at');
    }
});

it('leaves untracked files alone and deletes tracked artifacts at autocommit', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Artifact', 'slug' => 'w4a-artifact', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    w4aSeedEvents($property->id);
    $exportId = w4aExport($user, $property->id, 'json');
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);

    $owner = OwnerContext::resolve();
    $record = SignalReportExport::query()->findOrFail($exportId);
    $storagePath = (string) $record->storage_path;
    $orphan = 'signals/exports/' . Str::uuid7() . '/' . Str::uuid7() . '.enc';
    OwnerFilesystem::put($owner, $orphan, 'crashed-worker');

    expect(SignalReportExportArtifact::query()->where('export_id', $exportId)->first()?->status)->toBe(ReportExportArtifactStatus::Published);

    SignalReportExport::query()->whereKey($exportId)->update(['expires_at' => CarbonImmutable::now()->subSecond()]);
    app(ProcessReportExports::class)->run(1);

    expect(SignalReportExport::query()->whereKey($exportId)->exists())->toBeFalse()
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue()
        ->and(OwnerFilesystem::exists($owner, $orphan))->toBeTrue()
        ->and(SignalReportExportArtifact::query()->where('export_id', $exportId)->first()?->status)->toBe(ReportExportArtifactStatus::CleanupPending);

    $result = app(CleanupReportExportArtifacts::class)->run();
    $retiredArtifact = SignalReportExportArtifact::query()->where('export_id', $exportId)->first();

    expect($result['claimed'])->toBeGreaterThanOrEqual(1)
        ->and($result['deleted'])->toBeGreaterThanOrEqual(1)
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeFalse()
        ->and(OwnerFilesystem::exists($owner, $orphan))->toBeTrue()
        ->and($retiredArtifact?->status)->toBe(ReportExportArtifactStatus::Deleted)
        ->and($retiredArtifact?->retired_at)->not->toBeNull()
        ->and($retiredArtifact?->purged_at)->not->toBeNull();

    $exitCode = Artisan::call('signals:cleanup-report-export-artifacts', ['--health' => true]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('"pending_cleanup":0');
});

it('fails closed for processing and cleanup inside an enclosing transaction', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'W4A Tx Guard', 'slug' => 'w4a-tx-guard', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    w4aSeedEvents($property->id);
    $exportId = w4aExport($user, $property->id, 'json');
    $owner = OwnerContext::resolve();

    $processCounts = null;
    $cleanupCounts = null;

    DB::transaction(static function () use (&$processCounts, &$cleanupCounts): void {
        $processCounts = app(ProcessReportExports::class)->run();
        $cleanupCounts = app(CleanupReportExportArtifacts::class)->run();
    });

    expect($processCounts)->toBe(['ready' => 0, 'retry' => 0, 'failed' => 0, 'expired' => 0])
        ->and($cleanupCounts['claimed'])->toBe(0)
        ->and($cleanupCounts['deleted'])->toBe(0)
        ->and(SignalReportExport::query()->whereKey($exportId)->value('status'))->toBe('pending')
        ->and(SignalReportExportArtifact::query()->where('export_id', $exportId)->count())->toBe(0);

    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);
    $record = SignalReportExport::query()->findOrFail($exportId);
    $storagePath = (string) $record->storage_path;
    expect(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();

    SignalReportExport::query()->whereKey($exportId)->update(['expires_at' => CarbonImmutable::now()->subSecond()]);
    expect(app(ProcessReportExports::class)->run()['expired'])->toBe(1);

    $insideCleanup = null;

    DB::transaction(static function () use (&$insideCleanup): void {
        $insideCleanup = app(CleanupReportExportArtifacts::class)->run();
    });

    expect($insideCleanup['claimed'])->toBe(0)
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue()
        ->and(SignalReportExportArtifact::query()->where('export_id', $exportId)->first()?->status)->toBe(ReportExportArtifactStatus::CleanupPending);

    $outsideCleanup = app(CleanupReportExportArtifacts::class)->run();

    expect($outsideCleanup['deleted'])->toBeGreaterThanOrEqual(1)
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeFalse()
        ->and(SignalReportExportArtifact::query()->where('export_id', $exportId)->first()?->status)->toBe(ReportExportArtifactStatus::Deleted);
});
