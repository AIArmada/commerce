<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ResolveSession;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EngineRace;

uses(SignalsEngineTestCase::class);

function engineSessionRepeats(): int
{
    return 5;
}

function engineSessionRendezvous(string $workdir, string $role, string $peer, string $sharedIdentifier, bool $holder): void
{
    if (! $holder) {
        EngineRace::awaitMarker($workdir . '/session-ready-' . $peer);
        EngineRace::publishDatabasePid($workdir . '/session-ready-' . $role);

        return;
    }

    SignalSession::creating(static function (SignalSession $model) use ($workdir, $role, $peer, $sharedIdentifier): bool {
        if ($model->session_identifier !== $sharedIdentifier) {
            return true;
        }

        file_put_contents($workdir . '/session-ready-' . $role, (string) getmypid());
        EngineRace::awaitBlockedPeer($workdir . '/session-ready-' . $peer);

        return true;
    });
}

it('rejects conflicting identities under genuine concurrent session creation', function (): void {
    $this->useEngine();

    for ($round = 0; $round < engineSessionRepeats(); $round++) {
        $property = $this->engineProperty('Engine Session Race');
        $propertyId = (string) $property->id;
        $sessionIdentifier = 'eng-session-' . Str::lower(Str::random(10));

        $payloads = [
            'earlier' => [
                'event_name' => 'custom.session-race',
                'anonymous_id' => 'eng-session-anon-a-' . Str::lower(Str::random(6)),
                'session_identifier' => $sessionIdentifier,
                'session_started_at' => '2026-10-04T10:00:00Z',
                'occurred_at' => '2026-10-04T10:00:00Z',
                'path' => '/earlier',
                'idempotency_key' => 'eng-session-a-' . Str::lower(Str::random(10)),
            ],
            'later' => [
                'event_name' => 'custom.session-race',
                'anonymous_id' => 'eng-session-anon-b-' . Str::lower(Str::random(6)),
                'session_identifier' => $sessionIdentifier,
                'session_started_at' => '2026-10-04T10:00:00Z',
                'occurred_at' => '2026-10-04T10:10:00Z',
                'path' => '/later',
                'idempotency_key' => 'eng-session-b-' . Str::lower(Str::random(10)),
            ],
        ];

        $results = EngineRace::run([
            'earlier' => static function (string $workdir) use ($propertyId, $payloads, $sessionIdentifier, $round): array {
                engineSessionRendezvous($workdir, 'earlier', 'later', $sessionIdentifier, $round % 2 === 0);

                try {
                    $eventId = (string) app(IngestSignalEvent::class)->handle(
                        TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                        $payloads['earlier'],
                        true
                    )->id;
                } catch (SignalConsentDenied) {
                    $eventId = null;
                }

                return [
                    'event_id' => $eventId,
                    'barrier' => [
                        'reached' => is_file($workdir . '/session-ready-earlier'),
                        'peer_seen' => is_file($workdir . '/session-ready-later'),
                    ],
                ];
            },
            'later' => static function (string $workdir) use ($propertyId, $payloads, $sessionIdentifier, $round): array {
                engineSessionRendezvous($workdir, 'later', 'earlier', $sessionIdentifier, $round % 2 !== 0);

                try {
                    $eventId = (string) app(IngestSignalEvent::class)->handle(
                        TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                        $payloads['later'],
                        true
                    )->id;
                } catch (SignalConsentDenied) {
                    $eventId = null;
                }

                return [
                    'event_id' => $eventId,
                    'barrier' => [
                        'reached' => is_file($workdir . '/session-ready-later'),
                        'peer_seen' => is_file($workdir . '/session-ready-earlier'),
                    ],
                ];
            },
        ]);

        expect($results['earlier']['barrier'])->toBe(['reached' => true, 'peer_seen' => true])
            ->and($results['later']['barrier'])->toBe(['reached' => true, 'peer_seen' => true])
            ->and(count(array_filter([$results['earlier']['event_id'], $results['later']['event_id']])))->toBe(1);

        $sessions = SignalSession::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->get();

        expect($sessions)->toHaveCount(1)
            ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->count())->toBe(1);

        $session = $sessions->sole();

        $event = SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->sole();

        expect($session->signal_identity_id)->toBe($event->signal_identity_id)
            ->and($session->bounced_at)->not->toBeNull();
    }
});

it('retains the latest session end under genuine concurrent creation without identities', function (): void {
    $this->useEngine();

    for ($round = 0; $round < engineSessionRepeats(); $round++) {
        $property = $this->engineProperty('Engine Session NoIdent');
        $propertyId = (string) $property->id;
        $sessionIdentifier = 'eng-session-noident-' . Str::lower(Str::random(10));

        $payloads = [
            'earlier' => [
                'event_name' => 'custom.session-race',
                'session_identifier' => $sessionIdentifier,
                'session_started_at' => '2026-10-04T10:00:00Z',
                'occurred_at' => '2026-10-04T10:00:00Z',
                'path' => '/earlier',
                'idempotency_key' => 'eng-session-noident-a-' . Str::lower(Str::random(10)),
            ],
            'later' => [
                'event_name' => 'custom.session-race',
                'session_identifier' => $sessionIdentifier,
                'session_started_at' => '2026-10-04T10:00:00Z',
                'occurred_at' => '2026-10-04T10:10:00Z',
                'path' => '/later',
                'idempotency_key' => 'eng-session-noident-b-' . Str::lower(Str::random(10)),
            ],
        ];

        $results = EngineRace::run([
            'earlier' => static function (string $workdir) use ($propertyId, $payloads, $sessionIdentifier, $round): array {
                engineSessionRendezvous($workdir, 'earlier', 'later', $sessionIdentifier, $round % 2 === 0);

                return [
                    'event_id' => (string) app(IngestSignalEvent::class)->handle(
                        TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                        $payloads['earlier'],
                        true
                    )->id,
                    'barrier' => [
                        'reached' => is_file($workdir . '/session-ready-earlier'),
                        'peer_seen' => is_file($workdir . '/session-ready-later'),
                    ],
                ];
            },
            'later' => static function (string $workdir) use ($propertyId, $payloads, $sessionIdentifier, $round): array {
                engineSessionRendezvous($workdir, 'later', 'earlier', $sessionIdentifier, $round % 2 !== 0);

                return [
                    'event_id' => (string) app(IngestSignalEvent::class)->handle(
                        TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                        $payloads['later'],
                        true
                    )->id,
                    'barrier' => [
                        'reached' => is_file($workdir . '/session-ready-later'),
                        'peer_seen' => is_file($workdir . '/session-ready-earlier'),
                    ],
                ];
            },
        ]);

        expect($results['earlier']['barrier'])->toBe(['reached' => true, 'peer_seen' => true])
            ->and($results['later']['barrier'])->toBe(['reached' => true, 'peer_seen' => true])
            ->and($results['earlier']['event_id'])->not->toBe($results['later']['event_id']);

        $sessions = SignalSession::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->get();

        expect($sessions)->toHaveCount(1)
            ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->count())->toBe(2);

        $session = $sessions->sole();

        expect($session->ended_at?->toAtomString())->toBe('2026-10-04T10:10:00+00:00')
            ->and($session->exit_path)->toBe('/later')
            ->and($session->duration_milliseconds)->toBe(600000)
            ->and($session->bounced_at)->toBeNull()
            ->and($session->signal_identity_id)->toBeNull();
    }
});

it('serializes overlapping session transactions in deterministic lock order', function (): void {
    $this->useEngine();

    for ($round = 0; $round < engineSessionRepeats(); $round++) {
        $property = $this->engineProperty('Engine Session Overlap');
        $propertyId = (string) $property->id;
        $sessionIdentifier = 'eng-session-overlap-' . Str::lower(Str::random(10));

        app(ResolveSession::class)->handle($property, null, [
            'session_identifier' => $sessionIdentifier,
            'session_started_at' => '2026-10-04T10:00:00Z',
        ]);

        $earlierPayload = [
            'event_name' => 'custom.session-overlap',
            'anonymous_id' => 'eng-overlap-anon-a-' . Str::lower(Str::random(6)),
            'session_identifier' => $sessionIdentifier,
            'session_started_at' => '2026-10-04T10:00:00Z',
            'occurred_at' => '2026-10-04T10:00:00Z',
            'path' => '/earlier',
            'idempotency_key' => 'eng-overlap-a-' . Str::lower(Str::random(10)),
        ];
        $laterPayload = [
            'event_name' => 'custom.session-overlap',
            'session_identifier' => $sessionIdentifier,
            'session_started_at' => '2026-10-04T10:00:00Z',
            'occurred_at' => '2026-10-04T10:10:00Z',
            'path' => '/later',
            'idempotency_key' => 'eng-overlap-b-' . Str::lower(Str::random(10)),
        ];

        $results = EngineRace::run([
            'holder' => static function (string $workdir) use ($propertyId, $earlierPayload): array {
                DB::beginTransaction();

                try {
                    $eventId = (string) app(IngestSignalEvent::class)->handle(
                        TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                        $earlierPayload,
                        true
                    )->id;

                    file_put_contents($workdir . '/overlap-holding', (string) getmypid());

                    EngineRace::awaitBlockedPeer($workdir . '/overlap-attempting');

                    DB::commit();

                    return ['event_id' => $eventId, 'holding_released' => true];
                } catch (Throwable $e) {
                    DB::rollBack();

                    throw $e;
                }
            },
            'updater' => static function (string $workdir) use ($propertyId, $laterPayload): array {
                EngineRace::awaitMarker($workdir . '/overlap-holding');
                EngineRace::publishDatabasePid($workdir . '/overlap-attempting');

                $eventId = (string) app(IngestSignalEvent::class)->handle(
                    TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                    $laterPayload,
                    true
                )->id;

                return ['event_id' => $eventId, 'saw_holding' => true, 'attempt_marked' => is_file($workdir . '/overlap-attempting')];
            },
        ]);

        expect($results['holder']['holding_released'])->toBeTrue()
            ->and($results['updater']['saw_holding'])->toBeTrue()
            ->and($results['updater']['attempt_marked'])->toBeTrue()
            ->and($results['holder']['event_id'])->not->toBe($results['updater']['event_id']);

        $sessions = SignalSession::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->get();

        expect($sessions)->toHaveCount(1)
            ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->count())->toBe(2);

        $session = $sessions->sole();

        expect($session->ended_at?->toAtomString())->toBe('2026-10-04T10:10:00+00:00')
            ->and($session->exit_path)->toBe('/later')
            ->and($session->duration_milliseconds)->toBe(600000)
            ->and($session->bounced_at)->toBeNull();
    }
});

it('keeps monotonic session ends for sequential out-of-order events across two connections', function (): void {
    $this->useEngine();

    $property = $this->engineProperty('Engine Session Order');
    $propertyId = (string) $property->id;

    $sessionIdentifier = 'eng-session-order-' . Str::lower(Str::random(6));

    $ingestOn = function (string $occurredAt, string $path, string $connection) use ($propertyId, $sessionIdentifier): SignalEvent {
        config()->set('database.default', $connection);

        try {
            return app(IngestSignalEvent::class)->handle(
                TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                [
                    'event_name' => 'custom.session-order',
                    'session_identifier' => $sessionIdentifier,
                    'session_started_at' => '2026-10-04T12:00:00Z',
                    'occurred_at' => $occurredAt,
                    'path' => $path,
                    'idempotency_key' => 'eng-order-' . Str::lower(Str::random(10)),
                ],
                true
            );
        } finally {
            config()->set('database.default', $this->engineConnection);
        }
    };

    $ingestOn('2026-10-04T12:00:00Z', '/first', $this->engineConnection);
    $ingestOn('2026-10-04T12:10:00Z', '/second', $this->engineSecondConnection);
    $late = $ingestOn('2026-10-04T12:05:00Z', '/late', $this->engineConnection);

    $session = $late->session->refresh();

    expect(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->count())->toBe(3)
        ->and($session->ended_at?->toAtomString())->toBe('2026-10-04T12:10:00+00:00')
        ->and($session->exit_path)->toBe('/second')
        ->and($session->duration_milliseconds)->toBe(600000)
        ->and($session->bounced_at)->toBeNull();
});
