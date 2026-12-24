<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Contracts\ReverseGeocoderContract;
use AIArmada\Signals\Contracts\SignalLocationResolverContract;
use AIArmada\Signals\Data\GeocodingResult;
use AIArmada\Signals\Data\SessionLocation;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IdentifySignalIdentity;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Actions\SignalLocationResolverPipeline;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\AppendProjectionWork;
use AIArmada\Signals\Features\Reporting\Actions\CleanupReportExportArtifacts;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportExports;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Actions\RequestReportExport;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Queries\ReadReportExport;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\EngineRace;

uses(SignalsEngineTestCase::class);

function wave2PolishSeedEvents(string $propertyId): void
{
    foreach (range(1, 3) as $index) {
        SignalEvent::query()->create([
            'tracked_property_id' => $propertyId,
            'consent_basis' => 'anonymous',
            'event_name' => 'custom.wave2export',
            'event_category' => 'engagement',
            'occurred_at' => '2026-10-01T12:00:00Z',
            'path' => '/catalog/' . $index,
        ]);
    }
}

function wave2PolishArtifact(Model $owner, string $exportId, string $token, ReportExportArtifactStatus $status, ?CarbonImmutable $leaseUntil = null, ?CarbonImmutable $cleanupAvailableAt = null): SignalReportExportArtifact
{
    return SignalReportExportArtifact::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
        'export_id' => $exportId,
        'claim_token' => $token,
        'storage_path' => 'signals/exports/' . $exportId . '/' . $token . '.enc',
        'status' => $status,
        'lease_until' => $leaseUntil,
        'cleanup_available_at' => $cleanupAvailableAt,
        'retired_at' => $status === ReportExportArtifactStatus::CleanupPending ? CarbonImmutable::now() : null,
    ]);
}

function wave2PolishCleanup(): void
{
    for ($attempt = 0; $attempt < 20; $attempt++) {
        if (app(CleanupReportExportArtifacts::class)->run()['claimed'] === 0) {
            return;
        }
    }
}

function wave2PolishRequestExport(Model $requester, string $propertyId): string
{
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);

    return app(RequestReportExport::class)->run(
        new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $propertyId, eventNames: ['custom.wave2export'], dimensions: ['path']),
        'json',
        $requester,
    );
}

it('defers receipts whose consent is temporarily locked while processing another visitor', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 defer');
    $consent = app(ManageSignalConsent::class);
    $heldToken = $consent->grant($property->id, 'held-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $freeToken = $consent->grant($property->id, 'free-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $accept = app(AcceptSignalInbox::class);
    $held = $accept->accept($property, ['event_name' => 'custom.wave2', 'idempotency_key' => 'held-event', 'consent_token' => $heldToken], false);
    $free = $accept->accept($property, ['event_name' => 'custom.wave2', 'idempotency_key' => 'free-event', 'consent_token' => $freeToken], false);
    $heldConsentId = SignalInbox::query()->findOrFail($held['receipt_id'])->consent_id;
    $await = static function (string $path): void {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Wave2 barrier timed out.');
            }

            usleep(1000);
        }
    };

    $results = EngineRace::run([
        'locked' => static function (string $dir) use ($heldConsentId, $await): bool {
            return DB::transaction(static function () use ($dir, $heldConsentId, $await): bool {
                SignalConsent::query()->forOwner()->whereKey($heldConsentId)->lockForUpdate()->firstOrFail();
                file_put_contents($dir . '/consent-locked', '1');
                $await($dir . '/inbox-done');

                return true;
            });
        },
        'other' => static function (string $dir) use ($await): array {
            $await($dir . '/consent-locked');
            $result = app(ProcessSignalInbox::class)->run();
            file_put_contents($dir . '/inbox-done', '1');

            return $result;
        },
    ]);

    expect($results['locked'])->toBeTrue()
        ->and($results['other']['processed'])->toBe(1)
        ->and($results['other']['skipped'])->toBe(1)
        ->and(SignalInbox::query()->findOrFail($held['receipt_id'])->status)->toBe('pending')
        ->and(SignalInbox::query()->findOrFail($held['receipt_id'])->attempts)->toBe(0)
        ->and(SignalInbox::query()->findOrFail($free['receipt_id'])->status)->toBe('processed');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and(SignalInbox::query()->findOrFail($held['receipt_id'])->status)->toBe('processed')
        ->and($property->events()->count())->toBe(2);
});

it('discards receipts for revoked and expired consent during inbox processing', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 discard');
    $consent = app(ManageSignalConsent::class);
    $revokedToken = $consent->grant($property->id, 'revoked-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $expiredToken = $consent->grant($property->id, 'expired-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $accept = app(AcceptSignalInbox::class);
    $revoked = $accept->accept($property, ['event_name' => 'custom.wave2', 'idempotency_key' => 'revoked-event', 'consent_token' => $revokedToken], false);
    $expired = $accept->accept($property, ['event_name' => 'custom.wave2', 'idempotency_key' => 'expired-event', 'consent_token' => $expiredToken], false);
    $revokedConsentId = SignalInbox::query()->findOrFail($revoked['receipt_id'])->consent_id;
    $expiredConsentId = SignalInbox::query()->findOrFail($expired['receipt_id'])->consent_id;
    SignalConsent::query()->forOwner()->whereKey($revokedConsentId)->update(['status' => 'withdrawn']);
    SignalConsent::query()->forOwner()->whereKey($expiredConsentId)->update(['expires_at' => CarbonImmutable::now()->subMinute()]);

    $result = app(ProcessSignalInbox::class)->run();

    expect($result['discarded'])->toBe(2)
        ->and($result['processed'])->toBe(0)
        ->and(SignalInbox::query()->findOrFail($revoked['receipt_id'])->status)->toBe('discarded')
        ->and(SignalInbox::query()->findOrFail($revoked['receipt_id'])->failure_code)->toBe('consent_unavailable')
        ->and(SignalInbox::query()->findOrFail($revoked['receipt_id'])->attempts)->toBe(1)
        ->and(SignalInbox::query()->findOrFail($revoked['receipt_id'])->payload)->toBeNull()
        ->and(SignalInbox::query()->findOrFail($expired['receipt_id'])->status)->toBe('discarded')
        ->and(SignalInbox::query()->findOrFail($expired['receipt_id'])->failure_code)->toBe('consent_unavailable')
        ->and($property->events()->count())->toBe(0);
});

it('runs inbox processing against consent withdrawal without deadlock across rounds', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 abba');
    $propertyId = (string) $property->id;
    $consent = app(ManageSignalConsent::class);

    foreach (range(1, 2) as $round) {
        $subject = 'abba-subject-' . $round;
        $token = $consent->grant($propertyId, $subject, ['analytics'], CarbonImmutable::now()->addDay());
        $payloads = [];

        foreach (range(1, 3) as $index) {
            $payloads[] = ['event_name' => 'custom.wave2', 'idempotency_key' => 'abba-' . $round . '-' . $index, 'consent_token' => $token, 'anonymous_id' => 'abba-visitor', 'session_identifier' => 'abba-session'];
        }

        app(AcceptSignalInbox::class)->acceptBatch($property, $payloads, false);

        EngineRace::run([
            'worker' => static fn (): array => app(ProcessSignalInbox::class)->run(),
            'withdraw' => static function () use ($propertyId, $subject): bool {
                app(ManageSignalConsent::class)->withdraw($propertyId, $subject);

                return true;
            },
        ]);

        $consentRow = SignalConsent::query()->forOwner()->where('tracked_property_id', $propertyId)
            ->where('subject_hash', $consent->subjectHash($propertyId, $subject))->firstOrFail();
        $receipts = SignalInbox::query()->forOwner()->where('consent_id', $consentRow->id)->get();

        expect($consentRow->status)->toBe('withdrawn')
            ->and($receipts->where('status', 'pending')->count())->toBe(0)
            ->and($receipts->every(static fn (SignalInbox $receipt): bool => $receipt->payload === null))->toBeTrue();

        $processed = $receipts->where('status', 'processed')->count();
        $events = $property->events()->where('consent_id', $consentRow->id)->count();

        expect($events)->toBe($processed);
    }
});

it('serializes concurrent first-time consent grants for the same subject', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 first grant');
    $propertyId = (string) $property->id;
    $expiresAt = CarbonImmutable::now()->addDay()->toIso8601String();
    $consentHash = app(ManageSignalConsent::class)->subjectHash($propertyId, 'first-subject');

    $results = EngineRace::run([
        'a' => static function () use ($propertyId, $expiresAt): string {
            return app(ManageSignalConsent::class)->grant($propertyId, 'first-subject', ['analytics'], CarbonImmutable::parse($expiresAt));
        },
        'b' => static function () use ($propertyId, $expiresAt): string {
            return app(ManageSignalConsent::class)->grant($propertyId, 'first-subject', ['analytics', 'identity_linkage'], CarbonImmutable::parse($expiresAt));
        },
    ]);

    $consents = SignalConsent::query()->forOwner()->where('tracked_property_id', $propertyId)
        ->where('subject_hash', $consentHash)->get();

    expect($consents->count())->toBe(1)
        ->and($consents->sole()->token_hash)->toBeIn([hash('sha256', $results['a']), hash('sha256', $results['b'])]);
});

it('accepts an unrelated visitor while another subject churns consent', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 unrelated');
    $propertyId = (string) $property->id;
    $consent = app(ManageSignalConsent::class);
    $visitorToken = $consent->grant($propertyId, 'visitor-a', ['analytics'], CarbonImmutable::now()->addDay());
    $payloads = [];

    foreach (range(1, 5) as $index) {
        $payloads[] = ['event_name' => 'custom.wave2', 'idempotency_key' => 'visitor-a-' . $index, 'consent_token' => $visitorToken];
    }

    $results = EngineRace::run([
        'visitor' => static function () use ($propertyId, $payloads): array {
            $accepted = 0;

            foreach ($payloads as $payload) {
                $receipt = app(AcceptSignalInbox::class)->accept(TrackedProperty::query()->findOrFail($propertyId), $payload, false);
                $accepted += $receipt['status'] === 'pending' ? 1 : 0;
            }

            return ['accepted' => $accepted];
        },
        'churn' => static function () use ($propertyId): array {
            $tokens = [];

            foreach (range(1, 8) as $iteration) {
                $tokens[] = app(ManageSignalConsent::class)->grant($propertyId, 'visitor-b', ['analytics'], CarbonImmutable::now()->addDay());
                app(ManageSignalConsent::class)->withdraw($propertyId, 'visitor-b');
            }

            return ['tokens' => $tokens];
        },
    ]);

    expect($results['visitor']['accepted'])->toBe(5);

    $replay = app(AcceptSignalInbox::class)->acceptBatch($property, [['event_name' => 'custom.wave2', 'idempotency_key' => 'visitor-b-replay', 'consent_token' => $results['churn']['tokens'][7]]], false);

    expect($replay[0])->toBe(['status' => 'rejected', 'code' => 'consent_denied'])
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(5)
        ->and($property->events()->count())->toBe(5);
});

it('blocks no consent withdrawal during slow geocoding and writes nothing back after withdrawal', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 geocoding');
    $propertyId = (string) $property->id;
    $token = app(ManageSignalConsent::class)->grant($propertyId, 'geo-subject', ['analytics', 'precise_location'], CarbonImmutable::now()->addDay());
    $consentRow = SignalConsent::query()->forOwner()->where('token_hash', hash('sha256', $token))->firstOrFail();
    $session = SignalSession::query()->create([
        'tracked_property_id' => $property->id,
        'consent_id' => $consentRow->id,
        'consent_basis' => 'consent',
        'session_identifier' => 'wave2-geo-session',
        'started_at' => CarbonImmutable::now(),
        'latitude' => 3.139,
        'longitude' => 101.6869,
        'geolocation_captured_at' => CarbonImmutable::now(),
    ]);
    $sessionId = (string) $session->id;
    config()->set('signals.features.geolocation.enabled', true);
    config()->set('signals.features.geolocation.reverse_geocode.enabled', true);
    $await = static function (string $path): void {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Wave2 geocoding barrier timed out.');
            }

            usleep(1000);
        }
    };

    $results = EngineRace::run([
        'geocode' => static function (string $dir) use ($sessionId, $await): array {
            config()->set('signals.features.geolocation.enabled', true);
            config()->set('signals.features.geolocation.reverse_geocode.enabled', true);
            $geocoder = new class($dir, $await) implements ReverseGeocoderContract
            {
                public int $calls = 0;

                public function __construct(private string $dir, private Closure $await) {}

                public function reverseGeocode(float $latitude, float $longitude): ?GeocodingResult
                {
                    $this->calls++;
                    file_put_contents($this->dir . '/geo-started', '1');
                    ($this->await)($this->dir . '/geo-released');

                    return new GeocodingResult('MY', 'Malaysia', 'Kuala Lumpur', 'Kuala Lumpur', '50000', 'Malaysia');
                }

                public function getProviderName(): string
                {
                    return 'wave2-slow';
                }
            };
            $resolver = new class implements SignalLocationResolverContract
            {
                public int $calls = 0;

                public function resolve(SessionLocation $location): void
                {
                    $this->calls++;
                }
            };
            $pipeline = new SignalLocationResolverPipeline;
            $pipeline->registerGeocoder($geocoder);
            $pipeline->registerGeocoder($geocoder);
            $pipeline->registerResolver($resolver);
            $pipeline->run(SignalSession::query()->forOwner()->findOrFail($sessionId));

            return ['geocoderCalls' => $geocoder->calls, 'resolverCalls' => $resolver->calls];
        },
        'withdraw' => static function (string $dir) use ($propertyId, $await): bool {
            $await($dir . '/geo-started');
            app(ManageSignalConsent::class)->withdraw($propertyId, 'geo-subject');
            file_put_contents($dir . '/geo-released', '1');

            return true;
        },
    ]);

    $fresh = SignalSession::query()->forOwner()->findOrFail($sessionId);

    expect($results['withdraw'])->toBeTrue()
        ->and($results['geocode']['geocoderCalls'])->toBe(1)
        ->and($results['geocode']['resolverCalls'])->toBe(0)
        ->and($fresh->reverse_geocoded_at)->toBeNull()
        ->and($fresh->resolved_country_code)->toBeNull()
        ->and($fresh->resolved_city)->toBeNull();
});

it('skips a busy property projection and processes another property', function (): void {
    $this->useEngine();
    $propertyA = $this->engineProperty('Wave2 projection a');
    $propertyB = $this->engineProperty('Wave2 projection b');
    $consent = app(ManageSignalConsent::class);
    $tokenA = $consent->grant($propertyA->id, 'proj-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $tokenB = $consent->grant($propertyB->id, 'proj-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $accept = app(AcceptSignalInbox::class);
    $accept->accept($propertyA, ['event_name' => 'custom.wave2', 'idempotency_key' => 'proj-a', 'consent_token' => $tokenA], false);
    $accept->accept($propertyB, ['event_name' => 'custom.wave2', 'idempotency_key' => 'proj-b', 'consent_token' => $tokenB], false);
    app(ProcessSignalInbox::class)->run();
    $await = static function (string $path): void {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Wave2 projection barrier timed out.');
            }

            usleep(1000);
        }
    };

    $shardA = (int) SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyA->id)->sole()->shard_id;

    $results = EngineRace::run([
        'holder' => static function (string $dir) use ($propertyA, $shardA, $await): bool {
            return DB::transaction(static function () use ($dir, $propertyA, $shardA, $await): bool {
                DB::selectOne("SELECT pg_advisory_xact_lock(hashtextextended('signals:projection:' || CAST(? AS text) || ':shard:' || CAST(? AS text), 0))", [$propertyA->id, $shardA]);
                file_put_contents($dir . '/projection-held', '1');
                $await($dir . '/projection-done');

                return true;
            });
        },
        'other' => static function (string $dir) use ($await): array {
            $await($dir . '/projection-held');
            $result = app(ProcessSignalProjections::class)->run();
            file_put_contents($dir . '/projection-done', '1');

            return $result;
        },
    ]);

    expect($results['holder'])->toBeTrue()
        ->and($results['other']['processed'])->toBe(1)
        ->and(SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyA->id)->count())->toBe(1)
        ->and(SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyB->id)->count())->toBe(0);

    expect(app(ProcessSignalProjections::class)->run()['processed'])->toBe(1)
        ->and(SignalProjectionWork::query()->count())->toBe(0)
        ->and(SignalDailyMetric::query()->forOwner()->where('tracked_property_id', $propertyA->id)->sole()->events)->toBe(1)
        ->and(SignalDailyMetric::query()->forOwner()->where('tracked_property_id', $propertyB->id)->sole()->events)->toBe(1);
});

it('projects incremental and rebuild work for one property without double counting', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 rebuild split');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'split-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $occurredAt = CarbonImmutable::now()->subHour();
    app(AcceptSignalInbox::class)->accept($property, ['event_name' => 'custom.wave2', 'idempotency_key' => 'split-event', 'consent_token' => $token, 'occurred_at' => $occurredAt->toIso8601String()], false);
    app(ProcessSignalInbox::class)->run();
    $event = $property->events()->sole();

    app(AppendProjectionWork::class)->append(
        (string) Str::uuid7(),
        $property->id,
        $property->owner_type,
        $property->owner_id === null ? null : (string) $property->owner_id,
        $event->occurred_at,
        null,
        workKind: SignalProjectionWork::KIND_REBUILD,
    );

    expect(SignalProjectionWork::query()->forOwner()->count())->toBe(2);

    $result = app(ProcessSignalProjections::class)->run();

    expect($result['processed'])->toBe(2)
        ->and(SignalProjectionWork::query()->forOwner()->count())->toBe(0)
        ->and(SignalDailyMetric::query()->forOwner()->where('tracked_property_id', $property->id)->sole()->events)->toBe(1);
});

it('commits completed days when a later day fails during range aggregation', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 per day');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'perday-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $firstDay = CarbonImmutable::now()->subDays(2);
    $secondDay = CarbonImmutable::now()->subDay();
    app(AcceptSignalInbox::class)->acceptBatch($property, [
        ['event_name' => 'custom.wave2', 'idempotency_key' => 'perday-1', 'consent_token' => $token, 'occurred_at' => $firstDay->setTime(8, 1)->toIso8601String()],
        ['event_name' => 'custom.wave2', 'idempotency_key' => 'perday-2', 'consent_token' => $token, 'occurred_at' => $secondDay->setTime(8, 1)->toIso8601String()],
    ], false);
    app(ProcessSignalInbox::class)->run();
    $failed = false;
    $secondDate = $secondDay->toDateString();

    DB::connection()->beforeExecuting(static function (string $query, array $bindings) use (&$failed, $secondDate): void {
        if (! $failed && str_contains($query, 'signal_daily_metrics') && in_array($secondDate, $bindings, true)) {
            $failed = true;

            throw new RuntimeException('Injected second day failure.');
        }
    });

    expect(fn () => app(AggregateDailyMetrics::class)->aggregateRange($firstDay, $secondDay))
        ->toThrow(RuntimeException::class, 'Injected second day failure.')
        ->and($failed)->toBeTrue()
        ->and(SignalDailyMetric::query()->forOwner()->where('tracked_property_id', $property->id)->where('date', $firstDay->toDateString())->exists())->toBeTrue()
        ->and(SignalDailyMetric::query()->forOwner()->where('tracked_property_id', $property->id)->where('date', $secondDate)->exists())->toBeFalse();
});

it('drains more than one worker chunk of uncontended receipts without false skips', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 bulk drain');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'bulk-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $payloads = [];

    foreach (range(1, 100) as $index) {
        $payloads[] = ['event_name' => 'custom.wave2bulk', 'idempotency_key' => 'bulk-' . $index, 'consent_token' => $token];
    }

    app(AcceptSignalInbox::class)->acceptBatch($property, $payloads, false);

    $result = app(ProcessSignalInbox::class)->run(100);

    expect($result['processed'])->toBe(100)
        ->and($result['skipped'])->toBe(0)
        ->and(SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(0)
        ->and($property->events()->count())->toBe(100);
});

it('skips only the row-locked receipt when draining a hundred receipts', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 bulk held');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'bulk-held-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $payloads = [];

    foreach (range(0, 99) as $index) {
        $payloads[] = ['event_name' => 'custom.wave2bulk', 'idempotency_key' => 'bulk-held-' . $index, 'consent_token' => $token];
    }

    $receipts = app(AcceptSignalInbox::class)->acceptBatch($property, $payloads, false);
    $now = CarbonImmutable::now();

    foreach ($receipts as $index => $receipt) {
        SignalInbox::query()->forOwner()->whereKey($receipt['receipt_id'])->update(['available_at' => $now->subSeconds(200 - $index)]);
    }

    $firstReceiptId = (string) $receipts[0]['receipt_id'];
    $await = static function (string $path): void {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Wave2 bulk barrier timed out.');
            }

            usleep(1000);
        }
    };

    $results = EngineRace::run([
        'locked' => static function (string $dir) use ($firstReceiptId, $await): bool {
            return DB::transaction(static function () use ($dir, $firstReceiptId, $await): bool {
                SignalInbox::query()->forOwner()->whereKey($firstReceiptId)->lockForUpdate()->firstOrFail();
                file_put_contents($dir . '/receipt-locked', '1');
                $await($dir . '/inbox-done');

                return true;
            });
        },
        'other' => static function (string $dir) use ($await): array {
            $await($dir . '/receipt-locked');
            $result = app(ProcessSignalInbox::class)->run(100);
            file_put_contents($dir . '/inbox-done', '1');

            return $result;
        },
    ]);

    expect($results['other']['processed'])->toBe(99)
        ->and($results['other']['skipped'])->toBe(1)
        ->and(SignalInbox::query()->forOwner()->findOrFail($firstReceiptId)->status)->toBe('pending')
        ->and($property->events()->count())->toBe(99);

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and(SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(0)
        ->and($property->events()->count())->toBe(100);
});

it('keeps canonical tier four lock order between inbox processing and identity ingestion across rounds', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 tier4');
    $propertyId = (string) $property->id;
    $consent = app(ManageSignalConsent::class);

    foreach (range(1, 3) as $round) {
        $subject = 'tier4-subject-' . $round;
        $token = $consent->grant($propertyId, $subject, ['analytics', 'identity_linkage'], CarbonImmutable::now()->addDay());
        $externalId = 'tier4-external-' . $round;
        $anonymousId = 'tier4-anonymous-' . $round;
        $payloads = [];

        foreach (range(1, 2) as $index) {
            $payloads[] = ['event_name' => 'custom.wave2tier4', 'idempotency_key' => 'tier4-' . $round . '-' . $index, 'consent_token' => $token, 'external_id' => $externalId, 'anonymous_id' => $anonymousId];
        }

        app(AcceptSignalInbox::class)->acceptBatch(TrackedProperty::query()->findOrFail($propertyId), $payloads, false);
        $identityPayload = ['external_id' => $externalId, 'anonymous_id' => $anonymousId, 'consent_token' => $token];

        if ($round === 3) {
            EngineRace::run([
                'inbox' => static fn (): array => app(ProcessSignalInbox::class)->run(10),
                'ingest' => static function () use ($propertyId, $identityPayload, $round): string {
                    return (string) app(IngestSignalEvent::class)->handle(
                        TrackedProperty::query()->findOrFail($propertyId),
                        [...$identityPayload, 'event_name' => 'custom.wave2tier4', 'idempotency_key' => 'tier4-' . $round . '-immediate'],
                        false,
                    )->id;
                },
            ]);
            $expectedEvents = 3;
        } else {
            EngineRace::run([
                'inbox' => static fn (): array => app(ProcessSignalInbox::class)->run(10),
                'identify' => static function () use ($propertyId, $identityPayload): string {
                    return (string) app(IdentifySignalIdentity::class)->handle(
                        TrackedProperty::query()->findOrFail($propertyId),
                        $identityPayload,
                    )->id;
                },
            ]);
            $expectedEvents = 2;
        }

        app(ProcessSignalInbox::class)->run(10);

        $consentRow = SignalConsent::query()->forOwner()->where('token_hash', hash('sha256', $token))->firstOrFail();
        $identity = $property->identities()->where('consent_id', $consentRow->id)->sole();

        expect($property->events()->where('consent_id', $consentRow->id)->count())->toBe($expectedEvents)
            ->and($property->identities()->where('consent_id', $consentRow->id)->count())->toBe(1)
            ->and($identity->external_id)->toBe($externalId)
            ->and($identity->anonymous_id)->toBe($anonymousId)
            ->and(SignalInbox::query()->forOwner()->where('consent_id', $consentRow->id)->where('status', 'pending')->count())->toBe(0);
    }
});

it('prunes expired telemetry concurrently with consent withdrawal without deadlock', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 prune race');
    $propertyId = (string) $property->id;
    $consent = app(ManageSignalConsent::class);
    $requester = $this->engineOwner;
    expect($requester)->not->toBeNull();
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);

    foreach (range(1, 2) as $round) {
        $expiredSubject = 'prune-expired-' . $round;
        $activeSubject = 'prune-active-' . $round;
        $expiredToken = $consent->grant($propertyId, $expiredSubject, ['analytics', 'precise_location'], CarbonImmutable::now()->addDay());
        app(AcceptSignalInbox::class)->accept($property, ['event_name' => 'custom.wave2prune', 'idempotency_key' => 'prune-stale-' . $round, 'consent_token' => $expiredToken], false);
        $expiredConsentId = (string) SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)->where('idempotency_key', 'prune-stale-' . $round)->value('consent_id');
        SignalConsent::query()->forOwner()->whereKey($expiredConsentId)->update(['expires_at' => CarbonImmutable::now()->subMinute()]);
        DB::table('signal_inbox')->where('idempotency_key', 'prune-stale-' . $round)->update(['created_at' => CarbonImmutable::now()->subDays(400)]);
        $expiredIdentity = SignalIdentity::query()->create([
            'tracked_property_id' => $propertyId, 'consent_id' => $expiredConsentId, 'consent_basis' => 'consent',
            'anonymous_id' => 'prune-expired-' . $round,
            'first_seen_at' => CarbonImmutable::now()->subDays(400), 'last_seen_at' => CarbonImmutable::now()->subDays(400),
        ]);
        $geoSession = SignalSession::query()->create([
            'tracked_property_id' => $propertyId, 'consent_id' => $expiredConsentId, 'consent_basis' => 'consent',
            'session_identifier' => 'prune-geo-' . $round,
            'started_at' => CarbonImmutable::now()->subDays(40),
            'latitude' => 3.139, 'longitude' => 101.6869,
            'geolocation_captured_at' => CarbonImmutable::now()->subDays(90),
        ]);
        $activeToken = $consent->grant($propertyId, $activeSubject, ['analytics'], CarbonImmutable::now()->addDay());
        app(AcceptSignalInbox::class)->accept($property, ['event_name' => 'custom.wave2prune', 'idempotency_key' => 'prune-active-' . $round, 'consent_token' => $activeToken, 'anonymous_id' => 'prune-active-anon-' . $round], false);
        app(ProcessSignalInbox::class)->run();
        $today = CarbonImmutable::now()->toDateString();
        $exportId = app(RequestReportExport::class)->run(new AnalyticsQuery($today, $today, propertyId: $propertyId, eventNames: ['custom.wave2prune'], dimensions: ['path']), 'json', $requester);
        expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1)
            ->and(SignalReportExport::query()->forOwner()->whereKey($exportId)->value('status'))->toBe('ready');

        $results = EngineRace::run([
            'prune' => static fn (): int => app(PruneSignalTelemetry::class)->run()['total'],
            'withdraw' => static function () use ($propertyId, $activeSubject): bool {
                app(ManageSignalConsent::class)->withdraw($propertyId, $activeSubject);

                return true;
            },
        ]);

        $expiredConsent = SignalConsent::query()->forOwner()->whereKey($expiredConsentId)->firstOrFail();
        $activeConsent = SignalConsent::query()->forOwner()->where('subject_hash', $consent->subjectHash($propertyId, $activeSubject))->firstOrFail();

        expect($results['withdraw'])->toBeTrue()
            ->and($expiredConsent->status)->toBe('expired')
            ->and($activeConsent->status)->toBe('withdrawn')
            ->and(SignalIdentity::query()->forOwner()->whereKey($expiredIdentity->id)->exists())->toBeFalse()
            ->and(SignalSession::query()->forOwner()->whereKey($geoSession->id)->value('latitude'))->toBeNull()
            ->and(SignalReportExport::query()->forOwner()->where('tracked_property_id', $propertyId)->count())->toBe(0);
    }
});

it('never processes a receipt pushed into retry backoff during claim', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 backoff');
    $propertyId = (string) $property->id;
    $token = app(ManageSignalConsent::class)->grant($propertyId, 'backoff-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $accepted = app(AcceptSignalInbox::class)->accept($property, ['event_name' => 'custom.wave2backoff', 'idempotency_key' => 'backoff-event', 'consent_token' => $token], false);
    $receiptId = (string) $accepted['receipt_id'];
    $await = static function (string $path): void {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Wave2 backoff barrier timed out.');
            }

            usleep(1000);
        }
    };

    $results = EngineRace::run([
        'holder' => static function (string $dir) use ($receiptId, $await): bool {
            return DB::transaction(static function () use ($dir, $receiptId, $await): bool {
                SignalInbox::query()->forOwner()->whereKey($receiptId)->lockForUpdate()->firstOrFail();
                file_put_contents($dir . '/receipt-locked', '1');
                $await($dir . '/inbox-done');
                SignalInbox::query()->forOwner()->whereKey($receiptId)->update(['available_at' => CarbonImmutable::now()->addHour()]);

                return true;
            });
        },
        'worker' => static function (string $dir) use ($await): array {
            $await($dir . '/receipt-locked');
            $result = app(ProcessSignalInbox::class)->run();
            file_put_contents($dir . '/inbox-done', '1');

            return $result;
        },
    ]);

    $receipt = SignalInbox::query()->forOwner()->findOrFail($receiptId);

    expect($results['worker']['processed'])->toBe(0)
        ->and($receipt->status)->toBe('pending')
        ->and($receipt->available_at->isFuture())->toBeTrue()
        ->and($property->events()->count())->toBe(0);

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(0)
        ->and($property->events()->count())->toBe(0);

    $receipt->update(['available_at' => CarbonImmutable::now()]);

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->count())->toBe(1);
});

it('blocks external geocoder disclosure while withdrawal is in flight and discards mid-flight results', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 geo fence');
    $propertyId = (string) $property->id;
    $token = app(ManageSignalConsent::class)->grant($propertyId, 'geo-fence-subject', ['analytics', 'precise_location'], CarbonImmutable::now()->addDay());
    $consentRow = SignalConsent::query()->forOwner()->where('token_hash', hash('sha256', $token))->firstOrFail();
    $consentId = (string) $consentRow->id;
    $session = SignalSession::query()->create([
        'tracked_property_id' => $property->id,
        'consent_id' => $consentRow->id,
        'consent_basis' => 'consent',
        'session_identifier' => 'wave2-geo-fence-session',
        'started_at' => CarbonImmutable::now(),
        'latitude' => 3.139,
        'longitude' => 101.6869,
        'geolocation_captured_at' => CarbonImmutable::now(),
    ]);
    $sessionId = (string) $session->id;

    $results = EngineRace::run([
        'withdrawer' => static function (string $dir) use ($consentId): bool {
            return DB::transaction(static function () use ($dir, $consentId): bool {
                SignalConsent::query()->forOwner()->whereKey($consentId)->lockForUpdate()->firstOrFail();
                SignalConsent::query()->forOwner()->whereKey($consentId)->update(['status' => 'withdrawn']);
                EngineRace::publishDatabasePid($dir . '/withdrawer.pid');
                file_put_contents($dir . '/consent-locked', '1');
                EngineRace::awaitBlockedPeer($dir . '/geocoder.pid');

                return true;
            });
        },
        'geocode' => static function (string $dir) use ($sessionId): array {
            config()->set('signals.features.geolocation.enabled', true);
            config()->set('signals.features.geolocation.reverse_geocode.enabled', true);
            $geocoder = new class implements ReverseGeocoderContract
            {
                public int $calls = 0;

                public function reverseGeocode(float $latitude, float $longitude): ?GeocodingResult
                {
                    $this->calls++;

                    return new GeocodingResult('MY', 'Malaysia', 'Kuala Lumpur', 'Kuala Lumpur', '50000', 'Malaysia');
                }

                public function getProviderName(): string
                {
                    return 'wave2-fence';
                }
            };
            EngineRace::awaitMarker($dir . '/consent-locked');
            EngineRace::publishDatabasePid($dir . '/geocoder.pid');
            $pipeline = new SignalLocationResolverPipeline;
            $pipeline->registerGeocoder($geocoder);
            $pipeline->run(SignalSession::query()->forOwner()->findOrFail($sessionId));

            return ['calls' => $geocoder->calls];
        },
    ]);

    expect($results['geocode']['calls'])->toBe(0)
        ->and(SignalSession::query()->forOwner()->findOrFail($sessionId)->reverse_geocoded_at)->toBeNull();

    config()->set('signals.features.geolocation.enabled', true);
    config()->set('signals.features.geolocation.reverse_geocode.enabled', true);
    $tokenB = app(ManageSignalConsent::class)->grant($propertyId, 'geo-midflight-subject', ['analytics', 'precise_location'], CarbonImmutable::now()->addDay());
    $consentB = SignalConsent::query()->forOwner()->where('token_hash', hash('sha256', $tokenB))->firstOrFail();
    $sessionB = SignalSession::query()->create([
        'tracked_property_id' => $property->id,
        'consent_id' => $consentB->id,
        'consent_basis' => 'consent',
        'session_identifier' => 'wave2-geo-midflight-session',
        'started_at' => CarbonImmutable::now(),
        'latitude' => 3.139,
        'longitude' => 101.6869,
        'geolocation_captured_at' => CarbonImmutable::now(),
    ]);
    $midflightGeocoder = new class($propertyId) implements ReverseGeocoderContract
    {
        public int $calls = 0;

        public function __construct(private string $propertyId) {}

        public function reverseGeocode(float $latitude, float $longitude): ?GeocodingResult
        {
            $this->calls++;
            app(ManageSignalConsent::class)->withdraw($this->propertyId, 'geo-midflight-subject');

            return new GeocodingResult('MY', 'Malaysia', 'Kuala Lumpur', 'Kuala Lumpur', '50000', 'Malaysia');
        }

        public function getProviderName(): string
        {
            return 'wave2-midflight';
        }
    };
    $pipelineB = new SignalLocationResolverPipeline;
    $pipelineB->registerGeocoder($midflightGeocoder);
    $pipelineB->run(SignalSession::query()->forOwner()->findOrFail($sessionB->id));

    expect($midflightGeocoder->calls)->toBe(1)
        ->and(SignalSession::query()->forOwner()->findOrFail($sessionB->id)->reverse_geocoded_at)->toBeNull();
});

it('keeps export rows and encrypted files when subject erasure rolls back', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 export rollback');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    app(ManageSignalConsent::class)->grant($property->id, 'wave2-export-rollback-subject', ['analytics'], CarbonImmutable::now()->addDay());
    wave2PolishSeedEvents($property->id);
    $exportId = wave2PolishRequestExport($owner, $property->id);
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);

    $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
    $storagePath = (string) $record->storage_path;
    expect(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();

    expect(static fn () => DB::transaction(static function () use ($property): void {
        app(ManageSignalSubject::class)->delete($property->id, 'wave2-export-rollback-subject');

        throw new RuntimeException('rollback probe');
    }))->toThrow(RuntimeException::class, 'rollback probe');

    expect(SignalReportExport::query()->forOwner()->whereKey($exportId)->exists())->toBeTrue()
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();
});

it('retires export artifacts atomically on committed subject erasure and deletes files via cleanup worker', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 export commit');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    app(ManageSignalConsent::class)->grant($property->id, 'wave2-export-commit-subject', ['analytics'], CarbonImmutable::now()->addDay());
    wave2PolishSeedEvents($property->id);
    $exportId = wave2PolishRequestExport($owner, $property->id);
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);

    $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
    $storagePath = (string) $record->storage_path;
    expect(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();

    app(ManageSignalSubject::class)->delete($property->id, 'wave2-export-commit-subject');

    expect(SignalReportExport::query()->forOwner()->whereKey($exportId)->exists())->toBeFalse()
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue()
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->first()?->status)->toBe(ReportExportArtifactStatus::CleanupPending);

    wave2PolishCleanup();

    expect(OwnerFilesystem::exists($owner, $storagePath))->toBeFalse()
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->first()?->status)->toBe(ReportExportArtifactStatus::Deleted);

    OwnerFilesystem::put($owner, $storagePath, 'untracked-leftover');
    expect(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();

    wave2PolishCleanup();

    expect(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();
});

it('leaves untracked export files alone without touching the ready export file', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 sweep');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    wave2PolishSeedEvents($property->id);
    $exportId = wave2PolishRequestExport($owner, $property->id);
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);

    $record = SignalReportExport::query()->forOwner()->findOrFail($exportId);
    $orphanSameExport = 'signals/exports/' . $exportId . '/' . Str::uuid7() . '.enc';
    $orphanMissingExport = 'signals/exports/' . Str::uuid7() . '/' . Str::uuid7() . '.enc';
    OwnerFilesystem::put($owner, $orphanSameExport, 'crashed-worker');
    OwnerFilesystem::put($owner, $orphanMissingExport, 'crashed-worker');

    app(ProcessReportExports::class)->run();
    wave2PolishCleanup();

    expect(OwnerFilesystem::exists($owner, $orphanSameExport))->toBeTrue()
        ->and(OwnerFilesystem::exists($owner, $orphanMissingExport))->toBeTrue()
        ->and(OwnerFilesystem::exists($owner, (string) $record->storage_path))->toBeTrue()
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->first()?->status)->toBe(ReportExportArtifactStatus::Published);
});

it('keeps active in-flight export files and deletes expired-lease artifacts durably while leaving untracked files alone', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 inflight');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    wave2PolishSeedEvents($property->id);
    $activeId = wave2PolishRequestExport($owner, $property->id);
    $staleId = wave2PolishRequestExport($owner, $property->id);
    $activeToken = (string) Str::uuid7();
    $staleToken = (string) Str::uuid7();
    $now = CarbonImmutable::now();

    SignalReportExport::query()->forOwner()->whereKey($activeId)->update([
        'status' => 'processing', 'claim_token' => $activeToken, 'lease_until' => $now->addMinutes(5), 'storage_path' => null,
    ]);
    SignalReportExport::query()->forOwner()->whereKey($staleId)->update([
        'status' => 'processing', 'claim_token' => $staleToken, 'lease_until' => $now->subMinutes(2), 'storage_path' => null, 'attempts' => 3,
    ]);
    wave2PolishArtifact($owner, $activeId, $activeToken, ReportExportArtifactStatus::Allocated, $now->addMinutes(5));
    wave2PolishArtifact($owner, $staleId, $staleToken, ReportExportArtifactStatus::Allocated, $now->subMinutes(2));

    $activeRelative = 'signals/exports/' . $activeId . '/' . $activeToken . '.enc';
    $staleRelative = 'signals/exports/' . $staleId . '/' . $staleToken . '.enc';
    $strayRelative = 'signals/exports/stray.enc';
    OwnerFilesystem::put($owner, $activeRelative, 'active-worker');
    OwnerFilesystem::put($owner, $staleRelative, 'stale-worker');
    OwnerFilesystem::put($owner, $strayRelative, 'stray-worker');

    app(ProcessReportExports::class)->run();
    wave2PolishCleanup();

    expect(OwnerFilesystem::exists($owner, $activeRelative))->toBeTrue()
        ->and(OwnerFilesystem::exists($owner, $staleRelative))->toBeFalse()
        ->and(OwnerFilesystem::exists($owner, $strayRelative))->toBeTrue();
});

it('retires export artifacts atomically with invalidation and deletes files only via cleanup', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 atomic invalidate');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    wave2PolishSeedEvents($property->id);
    $exportId = wave2PolishRequestExport($owner, $property->id);
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);

    $storagePath = (string) SignalReportExport::query()->forOwner()->findOrFail($exportId)->storage_path;

    expect(static fn () => DB::transaction(static function () use ($property): void {
        app(InvalidatePropertyExports::class)->invalidate($property->id);

        throw new RuntimeException('rollback probe');
    }))->toThrow(RuntimeException::class, 'rollback probe');

    expect(SignalReportExport::query()->forOwner()->whereKey($exportId)->exists())->toBeTrue()
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->first()?->status)->toBe(ReportExportArtifactStatus::Published)
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();

    app(InvalidatePropertyExports::class)->invalidate($property->id);

    expect(SignalReportExport::query()->forOwner()->whereKey($exportId)->exists())->toBeFalse()
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->first()?->status)->toBe(ReportExportArtifactStatus::CleanupPending)
        ->and(OwnerFilesystem::exists($owner, $storagePath))->toBeTrue();

    wave2PolishCleanup();

    expect(OwnerFilesystem::exists($owner, $storagePath))->toBeFalse()
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->first()?->status)->toBe(ReportExportArtifactStatus::Deleted);
});

it('bounds cleanup claims to paginated passes over many retired artifacts', function (): void {
    $this->useEngine();
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();

    $paths = [];
    $artifactIds = [];

    foreach (range(1, 125) as $index) {
        $exportId = (string) Str::uuid7();
        $token = (string) Str::uuid7();
        $paths[] = 'signals/exports/' . $exportId . '/' . $token . '.enc';
        $artifactIds[] = (string) wave2PolishArtifact($owner, $exportId, $token, ReportExportArtifactStatus::CleanupPending, null, CarbonImmutable::now()->subSecond())->id;
    }

    foreach ($paths as $path) {
        OwnerFilesystem::put($owner, $path, 'retired-worker');
    }

    $stray = 'signals/exports/stray-root.enc';
    OwnerFilesystem::put($owner, $stray, 'untracked-worker');

    $exitCode = Artisan::call('signals:cleanup-report-export-artifacts', ['--limit' => 50]);
    $commandOutput = json_decode(Artisan::output(), true);
    $first = is_array($commandOutput) ? (int) ($commandOutput['claimed'] ?? 0) : 0;
    $remainingAfterFirst = array_filter($paths, static fn (string $path): bool => OwnerFilesystem::exists($owner, $path));
    $second = app(CleanupReportExportArtifacts::class)->run(50);
    $third = app(CleanupReportExportArtifacts::class)->run(50);
    $remaining = array_filter($paths, static fn (string $path): bool => OwnerFilesystem::exists($owner, $path));

    for ($pass = 0; $pass < 30 && $remaining !== []; $pass++) {
        $extra = app(CleanupReportExportArtifacts::class)->run(50);
        expect($extra['claimed'])->toBeLessThanOrEqual(50);
        $remaining = array_filter($paths, static fn (string $path): bool => OwnerFilesystem::exists($owner, $path));
    }

    expect($exitCode)->toBe(0)
        ->and($first)->toBeLessThanOrEqual(50)
        ->and($remainingAfterFirst)->not->toBeEmpty()
        ->and($second['claimed'])->toBeLessThanOrEqual(50)
        ->and($third['claimed'])->toBeLessThanOrEqual(50)
        ->and($remaining)->toBeEmpty()
        ->and(SignalReportExportArtifact::query()->withoutOwnerScope()->whereIn('id', $artifactIds)->where('status', '!=', ReportExportArtifactStatus::Deleted->value)->count())->toBe(0)
        ->and(OwnerFilesystem::exists($owner, $stray))->toBeTrue();
});

it('does not delete a concurrently published export during locked cleanup recovery', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 publish wins');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    wave2PolishSeedEvents($property->id);
    $exportId = wave2PolishRequestExport($owner, $property->id);
    $token = (string) Str::uuid7();
    $relative = 'signals/exports/' . $exportId . '/' . $token . '.enc';
    $payload = '{"rows":[{"path":"/catalog/1"}]}';
    OwnerFilesystem::put($owner, $relative, Crypt::encryptString($payload) . "\n");
    SignalReportExport::query()->forOwner()->whereKey($exportId)->update([
        'status' => 'processing', 'claim_token' => $token,
        'lease_until' => CarbonImmutable::now()->subSecond(), 'storage_path' => null, 'attempts' => 1,
    ]);
    wave2PolishArtifact($owner, $exportId, $token, ReportExportArtifactStatus::Allocated, CarbonImmutable::now()->subSecond());

    $results = EngineRace::run([
        'publisher' => static function (string $dir) use ($exportId, $relative, $token): bool {
            return DB::transaction(static function () use ($dir, $exportId, $relative, $token): bool {
                SignalReportExport::query()->forOwner()->whereKey($exportId)->lockForUpdate()->firstOrFail(['id']);
                SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->where('claim_token', $token)->lockForUpdate()->firstOrFail(['id']);
                EngineRace::publishDatabasePid($dir . '/publisher.pid');
                file_put_contents($dir . '/publisher-locked', '1');
                EngineRace::awaitBlockedPeer($dir . '/sweeper.pid');
                SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->where('claim_token', $token)->update([
                    'status' => ReportExportArtifactStatus::Published->value,
                    'lease_until' => null, 'updated_at' => CarbonImmutable::now(),
                ]);
                SignalReportExport::query()->forOwner()->whereKey($exportId)->update([
                    'status' => 'ready', 'storage_path' => $relative,
                    'lease_until' => null, 'updated_at' => CarbonImmutable::now(),
                ]);

                return true;
            });
        },
        'sweeper' => static function (string $dir) use ($owner, $relative): bool {
            EngineRace::awaitMarker($dir . '/publisher-locked');
            EngineRace::publishDatabasePid($dir . '/sweeper.pid');
            app(CleanupReportExportArtifacts::class)->run(50);

            return OwnerFilesystem::exists($owner, $relative);
        },
    ]);

    expect($results['publisher'])->toBeTrue()
        ->and($results['sweeper'])->toBeTrue()
        ->and(OwnerFilesystem::exists($owner, $relative))->toBeTrue()
        ->and(SignalReportExport::query()->forOwner()->whereKey($exportId)->value('status'))->toBe('ready')
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->where('claim_token', $token)->sole()->status)->toBe(ReportExportArtifactStatus::Published);

    app(CleanupReportExportArtifacts::class)->run(50);
    app(CleanupReportExportArtifacts::class)->run(50);

    expect(OwnerFilesystem::exists($owner, $relative))->toBeTrue()
        ->and(SignalReportExportArtifact::query()->forOwner()->where('export_id', $exportId)->where('claim_token', $token)->sole()->status)->toBe(ReportExportArtifactStatus::Published);

    $download = app(ReadReportExport::class)->download($exportId, $owner);
    ob_start();
    ($download['stream'])();
    $streamed = (string) ob_get_clean();

    expect($download['format'])->toBe('json')
        ->and($streamed)->toBe($payload);
});

it('fences expired generation leases during cleanup recovery so slow publishers cannot land', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Wave2 fence sweep');
    $owner = $this->engineOwner;
    expect($owner)->not->toBeNull();
    wave2PolishSeedEvents($property->id);
    $pendingId = wave2PolishRequestExport($owner, $property->id);
    $failedId = wave2PolishRequestExport($owner, $property->id);
    $pendingToken = (string) Str::uuid7();
    $failedToken = (string) Str::uuid7();
    $pendingRelative = 'signals/exports/' . $pendingId . '/' . $pendingToken . '.enc';
    $failedRelative = 'signals/exports/' . $failedId . '/' . $failedToken . '.enc';
    OwnerFilesystem::put($owner, $pendingRelative, 'slow-worker');
    OwnerFilesystem::put($owner, $failedRelative, 'slow-worker');
    SignalReportExport::query()->forOwner()->whereKey($pendingId)->update([
        'status' => 'processing', 'claim_token' => $pendingToken,
        'lease_until' => CarbonImmutable::now()->subMinutes(2), 'storage_path' => null, 'attempts' => 1,
    ]);
    SignalReportExport::query()->forOwner()->whereKey($failedId)->update([
        'status' => 'processing', 'claim_token' => $failedToken,
        'lease_until' => CarbonImmutable::now()->subMinutes(2), 'storage_path' => null, 'attempts' => 3,
    ]);
    wave2PolishArtifact($owner, $pendingId, $pendingToken, ReportExportArtifactStatus::Allocated, CarbonImmutable::now()->subMinutes(2));
    wave2PolishArtifact($owner, $failedId, $failedToken, ReportExportArtifactStatus::Allocated, CarbonImmutable::now()->subMinutes(2));

    $cleanup = app(CleanupReportExportArtifacts::class)->run(50);
    wave2PolishCleanup();

    $pending = SignalReportExport::query()->forOwner()->whereKey($pendingId)->firstOrFail();
    $failed = SignalReportExport::query()->forOwner()->whereKey($failedId)->firstOrFail();
    $latePending = SignalReportExport::query()->forOwner()->whereKey($pendingId)
        ->where('status', 'processing')->where('claim_token', $pendingToken)->whereNull('invalidated_at')
        ->where('lease_until', '>', CarbonImmutable::now())
        ->update(['status' => 'ready', 'storage_path' => $pendingRelative]);
    $lateFailed = SignalReportExport::query()->forOwner()->whereKey($failedId)
        ->where('status', 'processing')->where('claim_token', $failedToken)->whereNull('invalidated_at')
        ->where('lease_until', '>', CarbonImmutable::now())
        ->update(['status' => 'ready', 'storage_path' => $failedRelative]);

    expect($cleanup['recovered_generation_leases'])->toBeGreaterThanOrEqual(2)
        ->and($cleanup['deleted'])->toBeGreaterThanOrEqual(2)
        ->and(OwnerFilesystem::exists($owner, $pendingRelative))->toBeFalse()
        ->and(OwnerFilesystem::exists($owner, $failedRelative))->toBeFalse()
        ->and($pending->status)->toBe('pending')
        ->and($pending->claim_token)->toBeNull()
        ->and($pending->lease_until)->toBeNull()
        ->and($failed->status)->toBe('failed')
        ->and($failed->failure_code)->toBe('lease_expired')
        ->and($failed->claim_token)->toBeNull()
        ->and($latePending)->toBe(0)
        ->and($lateFailed)->toBe(0);
});
