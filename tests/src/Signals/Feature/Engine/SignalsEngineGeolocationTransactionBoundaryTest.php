<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Contracts\ReverseGeocoderContract;
use AIArmada\Signals\Contracts\SignalLocationResolverContract;
use AIArmada\Signals\Data\GeocodingResult;
use AIArmada\Signals\Data\SessionLocation;
use AIArmada\Signals\Features\Ingestion\Actions\CaptureSignalGeolocation;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\SignalLocationResolverPipeline;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(SignalsEngineTestCase::class);

/**
 * @return array{property: TrackedProperty, consent: SignalConsent, session: SignalSession, token: string}
 */
function geoBoundarySeed(SignalsEngineTestCase $testCase, string $label, string $subject, string $sessionIdentifier, bool $withCoordinates): array
{
    $property = $testCase->engineProperty($label);
    $token = app(ManageSignalConsent::class)->grant($property->id, $subject, ['analytics', 'precise_location'], CarbonImmutable::now()->addDay());
    $consent = SignalConsent::query()->forOwner()->where('token_hash', hash('sha256', $token))->firstOrFail();

    $attributes = [
        'tracked_property_id' => $property->id,
        'consent_id' => $consent->id,
        'consent_basis' => 'consent',
        'session_identifier' => $sessionIdentifier,
        'started_at' => CarbonImmutable::now(),
    ];

    if ($withCoordinates) {
        $attributes['latitude'] = 3.139;
        $attributes['longitude'] = 101.6869;
        $attributes['geolocation_captured_at'] = CarbonImmutable::now();
    }

    $session = SignalSession::query()->create($attributes);

    return ['property' => $property, 'consent' => $consent, 'session' => $session, 'token' => $token];
}

function geoBoundaryEnableGeocoding(bool $async): void
{
    config()->set('signals.features.geolocation.enabled', true);
    config()->set('signals.features.geolocation.reverse_geocode.enabled', true);
    config()->set('signals.features.geolocation.reverse_geocode.async', $async);
}

function geoBoundaryGeocoder(?Closure $onCall = null, ?GeocodingResult $result = null, string $provider = 'geo-boundary-spy', bool $returnNull = false): ReverseGeocoderContract
{
    return new class($onCall, $result, $provider, $returnNull) implements ReverseGeocoderContract
    {
        /** @var list<array{int, bool}> */
        public array $observedTransactionStates = [];

        public int $calls = 0;

        public function __construct(
            private ?Closure $onCall,
            private ?GeocodingResult $result,
            private string $provider,
            private bool $returnNull,
        ) {}

        public function reverseGeocode(float $latitude, float $longitude): ?GeocodingResult
        {
            $this->calls++;
            $this->observedTransactionStates[] = [DB::connection()->transactionLevel(), DB::connection()->getPdo()->inTransaction()];

            if ($this->onCall !== null) {
                ($this->onCall)($latitude, $longitude);
            }

            if ($this->returnNull) {
                return null;
            }

            return $this->result ?? new GeocodingResult('MY', 'Malaysia', 'Kuala Lumpur', 'Kuala Lumpur', '50000', 'Malaysia');
        }

        public function getProviderName(): string
        {
            return $this->provider;
        }
    };
}

function geoBoundaryPipeline(ReverseGeocoderContract $geocoder): SignalLocationResolverPipeline
{
    $pipeline = new SignalLocationResolverPipeline;
    $pipeline->registerGeocoder($geocoder);
    app()->instance(SignalLocationResolverPipeline::class, $pipeline);

    return $pipeline;
}

/**
 * @param  array{property: TrackedProperty, token: string}  $seed
 * @return array<string, mixed>
 */
function geoBoundaryPayload(array $seed, string $sessionIdentifier, mixed $latitude = 3.139, mixed $longitude = 101.6869): array
{
    return [
        'session_identifier' => $sessionIdentifier,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'consent_token' => $seed['token'],
    ];
}

it('runs synchronous capture immediately outside any transaction', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary sync outside', 'geo-sync-outside-subject', 'geo-sync-outside-session', false);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder();
    geoBoundaryPipeline($spy);

    expect(DB::connection()->transactionLevel())->toBe(0);

    app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($seed, 'geo-sync-outside-session'), $seed['property']);

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(1)
        ->and($spy->observedTransactionStates)->toBe([[0, false]])
        ->and((float) $fresh->latitude)->toBe(3.139)
        ->and($fresh->reverse_geocoded_at)->not->toBeNull()
        ->and($fresh->resolved_country_code)->toBe('MY')
        ->and($fresh->resolved_city)->toBe('Kuala Lumpur');
});

it('defers synchronous capture until the outer transaction commits', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary sync inside', 'geo-sync-inside-subject', 'geo-sync-inside-session', false);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder();
    geoBoundaryPipeline($spy);

    DB::transaction(function () use ($seed, $spy): void {
        app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($seed, 'geo-sync-inside-session'), $seed['property']);

        expect($spy->calls)->toBe(0);
    });

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(1)
        ->and($spy->observedTransactionStates)->toBe([[0, false]])
        ->and($fresh->reverse_geocoded_at)->not->toBeNull()
        ->and($fresh->resolved_country_code)->toBe('MY');
});

it('makes zero provider calls when the outer transaction rolls back', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary rollback', 'geo-rollback-subject', 'geo-rollback-session', false);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder();
    geoBoundaryPipeline($spy);

    try {
        DB::transaction(function () use ($seed): void {
            app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($seed, 'geo-rollback-session'), $seed['property']);

            throw new RuntimeException('rollback-geo-boundary');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('rollback-geo-boundary');
    }

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(0)
        ->and($fresh->latitude)->toBeNull()
        ->and($fresh->longitude)->toBeNull()
        ->and($fresh->reverse_geocoded_at)->toBeNull()
        ->and($fresh->resolved_country_code)->toBeNull();
});

it('defers synchronous capture until the outermost of nested transactions commits', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary nested', 'geo-nested-subject', 'geo-nested-session', false);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder();
    geoBoundaryPipeline($spy);

    DB::transaction(function () use ($seed, $spy): void {
        DB::transaction(function () use ($seed, $spy): void {
            DB::transaction(function () use ($seed, $spy): void {
                app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($seed, 'geo-nested-session'), $seed['property']);

                expect($spy->calls)->toBe(0);
            });

            expect($spy->calls)->toBe(0);
        });

        expect($spy->calls)->toBe(0);
    });

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(1)
        ->and($spy->observedTransactionStates)->toBe([[0, false]])
        ->and($fresh->reverse_geocoded_at)->not->toBeNull()
        ->and($fresh->resolved_country_code)->toBe('MY');
});

it('fails closed for synchronous and asynchronous capture inside a raw PDO transaction', function (): void {
    $this->useEngine();

    foreach ([false, true] as $async) {
        $suffix = $async ? 'async' : 'sync';
        $seed = geoBoundarySeed($this, 'Geo boundary raw ' . $suffix, 'geo-raw-' . $suffix . '-subject', 'geo-raw-' . $suffix . '-session', false);
        geoBoundaryEnableGeocoding($async);
        $spy = geoBoundaryGeocoder();
        geoBoundaryPipeline($spy);
        Queue::fake();

        $pdo = DB::connection()->getPdo();
        $pdo->beginTransaction();

        try {
            expect(DB::connection()->transactionLevel())->toBe(0)
                ->and($pdo->inTransaction())->toBeTrue();

            app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($seed, 'geo-raw-' . $suffix . '-session'), $seed['property']);

            expect($seed['session']->fresh()->latitude)->toBeNull()
                ->and($seed['session']->fresh()->longitude)->toBeNull();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

        expect($spy->calls)->toBe(0)
            ->and($fresh->latitude)->toBeNull()
            ->and($fresh->reverse_geocoded_at)->toBeNull()
            ->and($fresh->resolved_country_code)->toBeNull();

        Queue::assertNothingPushed();
    }
});

it('fails closed for direct pipeline runs inside Laravel and raw PDO transactions', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary direct guard', 'geo-direct-guard-subject', 'geo-direct-guard-session', true);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder();
    $pipeline = geoBoundaryPipeline($spy);
    $session = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    DB::transaction(function () use ($pipeline, $session, $spy): void {
        $pipeline->run($session);

        expect($spy->calls)->toBe(0);
    });

    $pdo = DB::connection()->getPdo();
    $pdo->beginTransaction();

    try {
        $pipeline->run($session);
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(0)
        ->and($fresh->reverse_geocoded_at)->toBeNull()
        ->and($fresh->resolved_country_code)->toBeNull();
});

it('makes zero provider calls when consent is withdrawn inside the outer transaction', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary withdraw inside', 'geo-withdraw-inside-subject', 'geo-withdraw-inside-session', false);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder();
    geoBoundaryPipeline($spy);

    DB::transaction(function () use ($seed, $spy): void {
        app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($seed, 'geo-withdraw-inside-session'), $seed['property']);

        app(ManageSignalConsent::class)->withdraw($seed['property']->id, 'geo-withdraw-inside-subject');

        expect($spy->calls)->toBe(0);
    });

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(0)
        ->and($fresh->reverse_geocoded_at)->toBeNull()
        ->and($fresh->resolved_country_code)->toBeNull();
});

it('discards the provider result when consent is withdrawn during the provider request', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary withdraw during', 'geo-withdraw-during-subject', 'geo-withdraw-during-session', true);
    geoBoundaryEnableGeocoding(false);

    $spy = geoBoundaryGeocoder(static function () use ($seed): void {
        app(ManageSignalConsent::class)->withdraw($seed['property']->id, 'geo-withdraw-during-subject');
    });
    $pipeline = geoBoundaryPipeline($spy);
    $resolver = new class implements SignalLocationResolverContract
    {
        public int $calls = 0;

        public function resolve(SessionLocation $location): void
        {
            $this->calls++;
        }
    };
    $pipeline->registerResolver($resolver);

    $pipeline->run(SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail());

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(1)
        ->and($spy->observedTransactionStates)->toBe([[0, false]])
        ->and($resolver->calls)->toBe(0)
        ->and($fresh->reverse_geocoded_at)->toBeNull()
        ->and($fresh->resolved_country_code)->toBeNull()
        ->and($fresh->latitude)->toBeNull()
        ->and($fresh->longitude)->toBeNull();
});

it('re-linearizes authorization before each fallback geocoder and stops after withdrawal', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary fallback', 'geo-subject', 'geocoder-relin-session', true);
    geoBoundaryEnableGeocoding(false);

    $first = geoBoundaryGeocoder(static function () use ($seed): void {
        app(ManageSignalConsent::class)->withdraw($seed['property']->id, 'geo-subject');
    }, provider: 'primary', returnNull: true);
    $second = geoBoundaryGeocoder(provider: 'fallback');

    $pipeline = new SignalLocationResolverPipeline;
    $pipeline->registerGeocoder($first);
    $pipeline->registerGeocoder($second);
    $resolver = new class implements SignalLocationResolverContract
    {
        public int $calls = 0;

        public function resolve(SessionLocation $location): void
        {
            $this->calls++;
        }
    };
    $pipeline->registerResolver($resolver);
    $pipeline->run(SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail());

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($first->calls)->toBe(1)
        ->and($second->calls)->toBe(0)
        ->and($resolver->calls)->toBe(0)
        ->and($fresh->reverse_geocoded_at)->toBeNull()
        ->and($fresh->latitude)->toBeNull()
        ->and($fresh->longitude)->toBeNull()
        ->and($fresh->geolocation_captured_at)->toBeNull();
});

it('observes autocommit state inside the provider during a direct pipeline run', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary spy state', 'geo-spy-state-subject', 'geo-spy-state-session', true);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder();
    $pipeline = geoBoundaryPipeline($spy);

    $pipeline->run(SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail());

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(1)
        ->and($spy->observedTransactionStates)->toBe([[0, false]])
        ->and($fresh->reverse_geocoded_at)->not->toBeNull()
        ->and($fresh->resolved_country_code)->toBe('MY');
});

it('makes zero provider calls for invalid coordinates via capture and direct pipeline runs', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary invalid', 'geo-invalid-subject', 'geo-invalid-session', false);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder();
    $pipeline = geoBoundaryPipeline($spy);

    foreach ([[95.0, 101.6869], [3.139, 200.0], [INF, 101.6869], [3.139, NAN]] as $index => [$latitude, $longitude]) {
        $sessionIdentifier = 'geo-invalid-capture-' . $index;
        SignalSession::query()->create([
            'tracked_property_id' => $seed['property']->id,
            'consent_id' => $seed['consent']->id,
            'consent_basis' => 'consent',
            'session_identifier' => $sessionIdentifier,
            'started_at' => CarbonImmutable::now(),
        ]);

        app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($seed, $sessionIdentifier, $latitude, $longitude), $seed['property']);
    }

    foreach ([[95.0, 101.6869], [3.139, 200.0]] as $index => [$latitude, $longitude]) {
        $direct = SignalSession::query()->create([
            'tracked_property_id' => $seed['property']->id,
            'consent_id' => $seed['consent']->id,
            'consent_basis' => 'consent',
            'session_identifier' => 'geo-invalid-direct-' . $index,
            'started_at' => CarbonImmutable::now(),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'geolocation_captured_at' => CarbonImmutable::now(),
        ]);

        $pipeline->run($direct);
    }

    $notFinite = SignalSession::query()->create([
        'tracked_property_id' => $seed['property']->id,
        'consent_id' => $seed['consent']->id,
        'consent_basis' => 'consent',
        'session_identifier' => 'geo-invalid-direct-nan',
        'started_at' => CarbonImmutable::now(),
        'latitude' => 3.139,
        'longitude' => 101.6869,
        'geolocation_captured_at' => CarbonImmutable::now(),
    ]);
    SignalSession::query()->whereKey($notFinite->id)->update(['longitude' => DB::raw("'NaN'::numeric")]);
    $pipeline->run($notFinite->fresh());

    expect($spy->calls)->toBe(0)
        ->and(SignalSession::query()->forOwner()->where('tracked_property_id', $seed['property']->id)->whereNotNull('reverse_geocoded_at')->count())->toBe(0)
        ->and(SignalSession::query()->forOwner()->where('session_identifier', 'geo-invalid-capture-0')->firstOrFail()->latitude)->toBeNull();
});

it('rolls back reverse geocoding when an enrichment resolver fails and allows retry', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary resolver retry', 'geo-retry-subject', 'location-retry-session', true);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder();
    $pipeline = geoBoundaryPipeline($spy);
    $resolver = new class implements SignalLocationResolverContract
    {
        public int $calls = 0;

        public function resolve(SessionLocation $location): void
        {
            $this->calls++;

            if ($this->calls === 1) {
                throw new RuntimeException('enrichment failed');
            }
        }
    };
    $pipeline->registerResolver($resolver);
    $session = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect(fn () => $pipeline->run($session))->toThrow(RuntimeException::class, 'enrichment failed')
        ->and($session->fresh()->reverse_geocoded_at)->toBeNull()
        ->and($session->fresh()->resolved_country_code)->toBeNull();

    $pipeline->run($session->fresh());

    expect($session->fresh()->reverse_geocoded_at)->not->toBeNull()
        ->and($session->fresh()->resolved_country_code)->toBe('MY')
        ->and($resolver->calls)->toBe(2);

    $pipeline->run($session->fresh());

    expect($resolver->calls)->toBe(2)
        ->and($spy->calls)->toBe(2);
});

it('defers asynchronous capture on the sync queue until the outer transaction commits', function (): void {
    $this->useEngine();
    config()->set('queue.default', 'sync');
    $seed = geoBoundarySeed($this, 'Geo boundary async sync', 'geo-async-sync-subject', 'geo-async-sync-session', false);
    geoBoundaryEnableGeocoding(true);
    $spy = geoBoundaryGeocoder();
    geoBoundaryPipeline($spy);

    DB::transaction(function () use ($seed, $spy): void {
        app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($seed, 'geo-async-sync-session'), $seed['property']);

        expect($spy->calls)->toBe(0);
    });

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(1)
        ->and($spy->observedTransactionStates)->toBe([[0, false]])
        ->and($fresh->reverse_geocoded_at)->not->toBeNull()
        ->and($fresh->resolved_country_code)->toBe('MY');
});

it('makes zero asynchronous provider calls on the sync queue when the outer transaction rolls back', function (): void {
    $this->useEngine();
    config()->set('queue.default', 'sync');
    $seed = geoBoundarySeed($this, 'Geo boundary async sync rollback', 'geo-async-sync-rollback-subject', 'geo-async-sync-rollback-session', false);
    geoBoundaryEnableGeocoding(true);
    $spy = geoBoundaryGeocoder();
    geoBoundaryPipeline($spy);

    try {
        DB::transaction(function () use ($seed, $spy): void {
            app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($seed, 'geo-async-sync-rollback-session'), $seed['property']);

            expect($spy->calls)->toBe(0);

            throw new RuntimeException('rollback-async-sync');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('rollback-async-sync');
    }

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(0)
        ->and($fresh->reverse_geocoded_at)->toBeNull()
        ->and($fresh->resolved_country_code)->toBeNull();
});

it('makes zero provider calls when an inner nested transaction rolls back before the outer commit', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary inner rollback', 'geo-inner-rollback-subject', 'geo-inner-rollback-session', false);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder();
    geoBoundaryPipeline($spy);

    DB::transaction(function () use ($seed, $spy): void {
        try {
            DB::transaction(function () use ($seed, $spy): void {
                app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($seed, 'geo-inner-rollback-session'), $seed['property']);

                expect($spy->calls)->toBe(0);

                throw new RuntimeException('inner-rollback');
            });
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBe('inner-rollback');
        }

        expect($spy->calls)->toBe(0);
    });

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(0)
        ->and($fresh->reverse_geocoded_at)->toBeNull()
        ->and($fresh->resolved_country_code)->toBeNull();
});

it('restores the deferred job owner context after OwnerContext::withOwner exits before the outer commit', function (): void {
    $this->useEngine();

    $otherOwner = User::query()->create([
        'name' => 'Other Owner',
        'email' => 'geo-other-owner@example.com',
        'password' => 'secret',
    ]);

    $tenantSeed = geoBoundarySeed($this, 'Geo boundary owner restore tenant', 'geo-owner-restore-tenant-subject', 'geo-owner-restore-tenant-session', false);
    $globalSeed = OwnerContext::withOwner(null, function (): array {
        $property = TrackedProperty::query()->create([
            'name' => 'Geo boundary owner restore global',
            'slug' => 'geo-owner-restore-global-' . Str::lower(Str::random(8)),
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
        app(ConsentTokenResolver::class)->resolve($property->id, []);
        $token = app(ManageSignalConsent::class)->grant($property->id, 'geo-owner-restore-global-subject', ['analytics', 'precise_location'], CarbonImmutable::now()->addDay());
        $consent = SignalConsent::query()->forOwner()->where('token_hash', hash('sha256', $token))->firstOrFail();
        $session = SignalSession::query()->create([
            'tracked_property_id' => $property->id,
            'consent_id' => $consent->id,
            'consent_basis' => 'consent',
            'session_identifier' => 'geo-owner-restore-global-session',
            'started_at' => CarbonImmutable::now(),
        ]);

        return ['property' => $property, 'consent' => $consent, 'session' => $session, 'token' => $token];
    });

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($otherOwner));
    geoBoundaryEnableGeocoding(false);

    $tenantSpy = geoBoundaryGeocoder();
    geoBoundaryPipeline($tenantSpy);

    DB::transaction(function () use ($tenantSeed, $tenantSpy): void {
        app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($tenantSeed, 'geo-owner-restore-tenant-session'), $tenantSeed['property']);

        expect($tenantSpy->calls)->toBe(0);
    });

    $tenantFresh = OwnerContext::withOwner($this->engineOwner, fn () => SignalSession::query()->forOwner()->whereKey($tenantSeed['session']->id)->firstOrFail());

    expect($tenantSpy->calls)->toBe(1)
        ->and($tenantSpy->observedTransactionStates)->toBe([[0, false]])
        ->and($tenantFresh->reverse_geocoded_at)->not->toBeNull()
        ->and($tenantFresh->resolved_country_code)->toBe('MY');

    $globalSpy = geoBoundaryGeocoder(provider: 'geo-global-spy');
    geoBoundaryPipeline($globalSpy);

    DB::transaction(function () use ($globalSeed, $globalSpy): void {
        app(CaptureSignalGeolocation::class)->handle(geoBoundaryPayload($globalSeed, 'geo-owner-restore-global-session'), $globalSeed['property']);

        expect($globalSpy->calls)->toBe(0);
    });

    $globalFresh = OwnerContext::withOwner(null, fn () => SignalSession::query()->forOwner()->whereKey($globalSeed['session']->id)->firstOrFail());

    expect($globalSpy->calls)->toBe(1)
        ->and($globalSpy->observedTransactionStates)->toBe([[0, false]])
        ->and($globalFresh->reverse_geocoded_at)->not->toBeNull()
        ->and($globalFresh->resolved_country_code)->toBe('MY');
});

it('discards the geocoded result when latitude becomes NaN during the provider request', function (): void {
    $this->useEngine();
    $seed = geoBoundarySeed($this, 'Geo boundary phase three nan', 'geo-phase-three-nan-subject', 'geo-phase-three-nan-session', true);
    geoBoundaryEnableGeocoding(false);
    $spy = geoBoundaryGeocoder(static function () use ($seed): void {
        SignalSession::query()->forOwner()->whereKey($seed['session']->id)->update(['latitude' => DB::raw("'NaN'::numeric")]);
    });
    $pipeline = geoBoundaryPipeline($spy);

    $pipeline->run(SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail());

    $fresh = SignalSession::query()->forOwner()->whereKey($seed['session']->id)->firstOrFail();

    expect($spy->calls)->toBe(1)
        ->and($fresh->reverse_geocoded_at)->toBeNull()
        ->and($fresh->resolved_country_code)->toBeNull();
});
