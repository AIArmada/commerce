<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\Signals\Contracts\ReverseGeocoderContract;
use AIArmada\Signals\Contracts\SignalLocationResolverContract;
use AIArmada\Signals\Data\GeocodingResult;
use AIArmada\Signals\Data\SessionLocation;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IdentifySignalIdentity;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\SignalLocationResolverPipeline;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\AppendProjectionWork;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EngineRace;

uses(SignalsEngineTestCase::class);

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

    $results = EngineRace::run([
        'holder' => static function (string $dir) use ($propertyA, $await): bool {
            return DB::transaction(static function () use ($dir, $propertyA, $await): bool {
                DB::selectOne("SELECT pg_advisory_xact_lock(hashtextextended('signals:projection:' || CAST(? AS text), 0))", [$propertyA->id]);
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
