<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EngineRace;

uses(SignalsEngineTestCase::class);

function engineIngestionRepeats(): int
{
    return 5;
}

function engineEventRendezvous(string $workdir, string $role, string $peer): void
{
    DB::connection()->beforeExecuting(static function (string $query) use ($workdir, $role, $peer): void {
        if (! str_contains($query, 'pg_advisory_xact_lock(hashtextextended(') || is_file($workdir . '/event-ready-' . $role)) {
            return;
        }

        file_put_contents($workdir . '/event-ready-' . $role, (string) getmypid());

        $deadline = microtime(true) + 60;

        while (! is_file($workdir . '/event-ready-' . $peer)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('event lock rendezvous timed out waiting for [' . $peer . '].');
            }

            usleep(1000);
        }
    });

    SignalEvent::creating(static function () use ($workdir, $role): bool {
        file_put_contents($workdir . '/event-insert-' . $role, '1');

        return true;
    });
}

it('persists exactly one event under genuine duplicate concurrent ingestion', function (): void {
    $this->useEngine();

    for ($round = 0; $round < engineIngestionRepeats(); $round++) {
        $property = $this->engineProperty('Engine Ingest Race');
        $propertyId = (string) $property->id;
        $key = 'eng-race-' . Str::lower(Str::random(10));
        $sessionA = 'eng-race-session-a-' . Str::lower(Str::random(10));
        $sessionB = 'eng-race-session-b-' . Str::lower(Str::random(10));
        $anonA = 'eng-race-anon-a-' . Str::lower(Str::random(10));
        $anonB = 'eng-race-anon-b-' . Str::lower(Str::random(10));

        $payloads = [
            'a' => [
                'event_name' => 'custom.race',
                'anonymous_id' => $anonA,
                'email' => 'race-a@example.com',
                'session_identifier' => $sessionA,
                'session_started_at' => '2026-10-04T10:00:00Z',
                'occurred_at' => '2026-10-04T10:00:00Z',
                'path' => '/race-a',
                'idempotency_key' => $key,
                'utm_source' => 'race-a',
            ],
            'b' => [
                'event_name' => 'custom.race',
                'anonymous_id' => $anonB,
                'email' => 'race-b@example.com',
                'session_identifier' => $sessionB,
                'session_started_at' => '2026-10-04T10:00:00Z',
                'occurred_at' => '2026-10-04T10:05:00Z',
                'path' => '/race-b',
                'idempotency_key' => $key,
                'utm_source' => 'race-b',
            ],
        ];

        $results = EngineRace::run([
            'a' => static function (string $workdir) use ($propertyId, $payloads): array {
                engineEventRendezvous($workdir, 'a', 'b');

                $eventId = (string) app(IngestSignalEvent::class)->handle(
                    TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                    $payloads['a'],
                    true
                )->id;

                return [
                    'event_id' => $eventId,
                    'barrier' => [
                        'reached' => is_file($workdir . '/event-ready-a'),
                        'peer_seen' => is_file($workdir . '/event-ready-b'),
                        'inserted' => is_file($workdir . '/event-insert-a'),
                    ],
                ];
            },
            'b' => static function (string $workdir) use ($propertyId, $payloads): array {
                engineEventRendezvous($workdir, 'b', 'a');

                $eventId = (string) app(IngestSignalEvent::class)->handle(
                    TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                    $payloads['b'],
                    true
                )->id;

                return [
                    'event_id' => $eventId,
                    'barrier' => [
                        'reached' => is_file($workdir . '/event-ready-b'),
                        'peer_seen' => is_file($workdir . '/event-ready-a'),
                        'inserted' => is_file($workdir . '/event-insert-b'),
                    ],
                ];
            },
        ]);

        expect($results['a']['barrier']['reached'])->toBeTrue()
            ->and($results['a']['barrier']['peer_seen'])->toBeTrue()
            ->and($results['b']['barrier']['reached'])->toBeTrue()
            ->and($results['b']['barrier']['peer_seen'])->toBeTrue()
            ->and((int) $results['a']['barrier']['inserted'] + (int) $results['b']['barrier']['inserted'])->toBe(1)
            ->and($results['a']['event_id'])->toBe($results['b']['event_id']);

        $events = SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->get();

        expect($events)->toHaveCount(1);

        $winner = $events->sole();

        $sessions = SignalSession::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->get();
        $identities = SignalIdentity::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->get();

        expect($sessions)->toHaveCount(1)
            ->and($identities)->toHaveCount(1);

        $session = $sessions->sole();
        $identity = $identities->sole();

        $expectedTag = $winner->path === '/race-a' ? 'a' : 'b';
        $expectedSession = $expectedTag === 'a' ? $sessionA : $sessionB;
        $expectedAnon = $expectedTag === 'a' ? $anonA : $anonB;
        $expectedEmail = 'race-' . $expectedTag . '@example.com';
        $loserSession = $expectedTag === 'a' ? $sessionB : $sessionA;
        $loserAnon = $expectedTag === 'a' ? $anonB : $anonA;

        expect($winner->id)->toBe($results['a']['event_id'])
            ->and($winner->idempotency_key)->toBe($key)
            ->and($winner->ingestion_source)->toBe(SignalEvent::INGESTION_SOURCE_TRUSTED)
            ->and((string) $winner->signal_session_id)->toBe((string) $session->id)
            ->and((string) $winner->signal_identity_id)->toBe((string) $identity->id)
            ->and($session->session_identifier)->toBe($expectedSession)
            ->and($session->exit_path)->toBe($winner->path)
            ->and($session->ended_at?->toAtomString())->toBe($winner->occurred_at->toAtomString())
            ->and($identity->anonymous_id)->toBe($expectedAnon)
            ->and($identity->email)->toBe($expectedEmail)
            ->and(SignalSession::query()->withoutOwnerScope()
                ->where('tracked_property_id', $propertyId)
                ->where('session_identifier', $loserSession)->count())->toBe(0)
            ->and(SignalIdentity::query()->withoutOwnerScope()
                ->where('tracked_property_id', $propertyId)
                ->where('anonymous_id', $loserAnon)->count())->toBe(0);
    }
});

it('persists both events when the same key races across browser and trusted sources', function (): void {
    $this->useEngine();

    for ($round = 0; $round < engineIngestionRepeats(); $round++) {
        $property = $this->engineProperty('Engine Source Race');
        $propertyId = (string) $property->id;
        $key = 'eng-source-' . Str::lower(Str::random(10));
        $sessionIdentifier = 'eng-source-session-' . Str::lower(Str::random(10));
        $anonymousId = 'eng-source-anon-' . Str::lower(Str::random(10));

        $browserPayload = [
            'event_name' => 'custom.source',
            'anonymous_id' => $anonymousId,
            'session_identifier' => $sessionIdentifier,
            'session_started_at' => '2026-10-04T10:00:00Z',
            'occurred_at' => '2026-10-04T10:00:00Z',
            'path' => '/browser',
            'idempotency_key' => $key,
        ];
        $trustedPayload = [
            'event_name' => 'custom.source',
            'anonymous_id' => $anonymousId,
            'session_identifier' => $sessionIdentifier,
            'session_started_at' => '2026-10-04T10:00:00Z',
            'occurred_at' => '2026-10-04T10:00:00Z',
            'path' => '/trusted',
            'idempotency_key' => $key,
            'source_event_id' => 'eng-source-' . Str::lower(Str::random(10)),
        ];

        $results = EngineRace::run([
            'browser' => static fn (): array => ['event_id' => (string) app(IngestSignalEvent::class)->handle(
                TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                $browserPayload,
                false
            )->id],
            'trusted' => static fn (): array => ['event_id' => (string) app(IngestSignalEvent::class)->handle(
                TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                $trustedPayload,
                true
            )->id],
        ]);

        expect($results['browser']['event_id'])->not->toBe($results['trusted']['event_id']);

        $events = SignalEvent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $propertyId)
            ->where('idempotency_key', $key)
            ->orderBy('ingestion_source')
            ->get();

        expect($events)->toHaveCount(2)
            ->and($events->pluck('ingestion_source')->all())->toEqualCanonicalizing([
                SignalEvent::INGESTION_SOURCE_BROWSER,
                SignalEvent::INGESTION_SOURCE_TRUSTED,
            ])
            ->and(SignalSession::query()->withoutOwnerScope()->where('tracked_property_id', $propertyId)->count())->toBe(1);
    }
});
