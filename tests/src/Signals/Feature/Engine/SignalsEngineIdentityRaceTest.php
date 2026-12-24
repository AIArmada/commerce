<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\IdentifySignalIdentity;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\IdentityLinkAdministration;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EngineRace;

uses(SignalsEngineTestCase::class);

function engineIdentityRepeats(): int
{
    return 5;
}

function engineIdentityRendezvous(string $workdir, string $role, string $peer, string $sharedExternalId): void
{
    if ($role !== 'a') {
        EngineRace::awaitMarker($workdir . '/ident-ready-' . $peer);
        EngineRace::publishDatabasePid($workdir . '/ident-ready-' . $role);

        return;
    }

    SignalIdentity::creating(static function (SignalIdentity $model) use ($workdir, $role, $peer, $sharedExternalId): bool {
        if ($model->external_id !== $sharedExternalId) {
            return true;
        }

        file_put_contents($workdir . '/ident-ready-' . $role, (string) getmypid());
        EngineRace::awaitBlockedPeer($workdir . '/ident-ready-' . $peer);

        return true;
    });
}

it('serializes concurrent external identity claims without losing caller transaction writes', function (): void {
    $this->useEngine();

    for ($round = 0; $round < engineIdentityRepeats(); $round++) {
        $property = $this->engineProperty('Engine Identity Race');
        $propertyId = (string) $property->id;
        $externalId = 'eng-ident-' . Str::lower(Str::random(10));
        $sentinelA = 'eng-ident-sentinel-a-' . Str::lower(Str::random(10));
        $sentinelB = 'eng-ident-sentinel-b-' . Str::lower(Str::random(10));

        $payload = [
            'external_id' => $externalId,
            'email' => 'race-identity@example.com',
        ];

        $results = EngineRace::run([
            'a' => static function (string $workdir) use ($propertyId, $payload, $externalId, $sentinelA): array {
                engineIdentityRendezvous($workdir, 'a', 'b', $externalId);

                $resolved = DB::transaction(function () use ($propertyId, $payload, $sentinelA): array {
                    $winnerId = (string) app(IdentifySignalIdentity::class)->handle(
                        TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                        $payload
                    )->id;

                    $sentinelId = (string) app(IdentifySignalIdentity::class)->handle(
                        TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                        ['external_id' => $sentinelA]
                    )->id;

                    return ['winner_id' => $winnerId, 'sentinel_id' => $sentinelId];
                }, 5);

                return [
                    'identity_id' => $resolved['winner_id'],
                    'sentinel_id' => $resolved['sentinel_id'],
                    'barrier' => [
                        'reached' => is_file($workdir . '/ident-ready-a'),
                        'peer_seen' => is_file($workdir . '/ident-ready-b'),
                    ],
                ];
            },
            'b' => static function (string $workdir) use ($propertyId, $payload, $externalId, $sentinelB): array {
                engineIdentityRendezvous($workdir, 'b', 'a', $externalId);

                $resolved = DB::transaction(function () use ($propertyId, $payload, $sentinelB): array {
                    $winnerId = (string) app(IdentifySignalIdentity::class)->handle(
                        TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                        $payload
                    )->id;

                    $sentinelId = (string) app(IdentifySignalIdentity::class)->handle(
                        TrackedProperty::query()->withoutOwnerScope()->findOrFail($propertyId),
                        ['external_id' => $sentinelB]
                    )->id;

                    return ['winner_id' => $winnerId, 'sentinel_id' => $sentinelId];
                }, 5);

                return [
                    'identity_id' => $resolved['winner_id'],
                    'sentinel_id' => $resolved['sentinel_id'],
                    'barrier' => [
                        'reached' => is_file($workdir . '/ident-ready-b'),
                        'peer_seen' => is_file($workdir . '/ident-ready-a'),
                    ],
                ];
            },
        ]);

        expect($results['a']['barrier'])->toBe(['reached' => true, 'peer_seen' => true])
            ->and($results['b']['barrier'])->toBe(['reached' => true, 'peer_seen' => true])
            ->and($results['a']['identity_id'])->toBe($results['b']['identity_id']);

        $identities = SignalIdentity::query()->withoutOwnerScope()
            ->where('tracked_property_id', $propertyId)
            ->where('external_id', $externalId)
            ->get();

        expect($identities)->toHaveCount(1)
            ->and((string) $identities->sole()->id)->toBe($results['a']['identity_id']);

        $sentinelRowA = SignalIdentity::query()->withoutOwnerScope()
            ->where('tracked_property_id', $propertyId)
            ->where('external_id', $sentinelA)
            ->first();
        $sentinelRowB = SignalIdentity::query()->withoutOwnerScope()
            ->where('tracked_property_id', $propertyId)
            ->where('external_id', $sentinelB)
            ->first();

        expect($sentinelRowA)->not->toBeNull()
            ->and((string) $sentinelRowA->id)->toBe($results['a']['sentinel_id'])
            ->and($sentinelRowB)->not->toBeNull()
            ->and((string) $sentinelRowB->id)->toBe($results['b']['sentinel_id']);
    }
});

it('recovers duplicate identity creation inside an outer transaction after a concurrent commit', function (): void {
    $this->useEngine();

    $property = $this->engineProperty('Engine Identity Outer');
    $externalId = 'eng-ident-outer-' . Str::lower(Str::random(10));
    $secondExternalId = 'eng-ident-outer-second-' . Str::lower(Str::random(10));

    DB::beginTransaction();

    try {
        SignalIdentity::query()
            ->where('tracked_property_id', $property->id)
            ->where('external_id', $externalId)
            ->first();

        DB::connection($this->engineSecondConnection)
            ->table((new SignalIdentity)->getTable())
            ->insert([
                'id' => (string) Str::uuid(),
                'tracked_property_id' => $property->id,
                'consent_id' => SignalConsent::query()->where('tracked_property_id', $property->id)->sole()->id,
                'consent_basis' => 'consent',
                'owner_type' => $property->owner_type,
                'owner_id' => $property->owner_id,
                'external_id' => $externalId,
                'email' => 'outer-first@example.com',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $identity = app(IdentifySignalIdentity::class)->handle($property, [
            'external_id' => $externalId,
            'email' => 'outer-second@example.com',
        ]);

        $winnerId = DB::connection($this->engineSecondConnection)
            ->table((new SignalIdentity)->getTable())
            ->where('tracked_property_id', $property->id)
            ->where('external_id', $externalId)
            ->value('id');

        expect((string) $identity->id)->toBe((string) $winnerId)
            ->and((string) $identity->external_id)->toBe($externalId);

        $second = app(IdentifySignalIdentity::class)->handle($property, [
            'external_id' => $secondExternalId,
        ]);

        expect((string) $second->id)->not->toBeEmpty();

        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }

    expect(SignalIdentity::query()->withoutOwnerScope()
        ->where('tracked_property_id', $property->id)
        ->where('external_id', $externalId)
        ->count())->toBe(1)
        ->and(SignalIdentity::query()->withoutOwnerScope()
            ->where('tracked_property_id', $property->id)
            ->where('external_id', $secondExternalId)
            ->count())->toBe(1);
});

it('conserves one anonymous identity under concurrent observations and refuses account reassignment', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Anonymous account switch');
    $propertyId = $property->id;
    $anonymous = 'shared-anonymous';

    $results = EngineRace::run([
        'first' => static fn (): string => app(IdentifySignalIdentity::class)->handle(TrackedProperty::query()->findOrFail($propertyId), ['anonymous_id' => $anonymous])->id,
        'second' => static fn (): string => app(IdentifySignalIdentity::class)->handle(TrackedProperty::query()->findOrFail($propertyId), ['anonymous_id' => $anonymous])->id,
    ]);

    $identify = app(IdentifySignalIdentity::class);
    $linked = $identify->handle($property, ['anonymous_id' => $anonymous, 'external_id' => 'account-a']);
    $other = $identify->handle($property, ['anonymous_id' => 'new-anonymous', 'external_id' => 'account-b']);

    expect($results['first'])->toBe($results['second'])
        ->and($linked->id)->toBe($results['first'])
        ->and(fn () => $identify->handle($property, ['anonymous_id' => $anonymous, 'external_id' => 'account-b']))->toThrow(SignalConsentDenied::class)
        ->and(fn () => $identify->handle($property, ['anonymous_id' => $anonymous, 'external_id' => 'account-c']))->toThrow(SignalConsentDenied::class)
        ->and($linked->fresh()->external_id)->toBe('account-a')
        ->and($other->fresh()->anonymous_id)->toBe('new-anonymous')
        ->and($property->identities()->count())->toBe(2);
});

it('keeps an original anonymous identifier and resolves additional linked device identifiers', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Identity aliases');
    $identify = app(IdentifySignalIdentity::class);
    $first = $identify->handle($property, ['external_id' => 'same-account', 'anonymous_id' => 'first-device']);
    $second = $identify->handle($property, ['external_id' => 'same-account', 'anonymous_id' => 'second-device']);

    expect($second->id)->toBe($first->id)
        ->and($second->anonymous_id)->toBe('first-device')
        ->and($second->anonymous_aliases)->toBe(['second-device'])
        ->and($identify->handle($property, ['anonymous_id' => 'first-device'])->id)->toBe($first->id)
        ->and($identify->handle($property, ['anonymous_id' => 'second-device'])->id)->toBe($first->id)
        ->and(fn () => $identify->handle($property, ['external_id' => 'other-account', 'anonymous_id' => 'second-device']))->toThrow(SignalConsentDenied::class)
        ->and($property->identities()->count())->toBe(1);
});

it('denies a concurrent account claim from another live consent grant without mutating either identity', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Independent grants');
    $propertyId = $property->id;
    $account = 'external-' . Str::lower(Str::random(12));
    $manage = app(ManageSignalConsent::class);
    $expires = CarbonImmutable::now()->addDay();
    $firstToken = $manage->grant($propertyId, 'independent-a', ['analytics', 'identity_linkage'], $expires);
    $secondToken = $manage->grant($propertyId, 'independent-b', ['analytics', 'identity_linkage'], $expires);
    $firstGrant = SignalConsent::query()->where('token_hash', hash('sha256', $firstToken))->sole();
    $secondGrant = SignalConsent::query()->where('token_hash', hash('sha256', $secondToken))->sole();

    $results = EngineRace::run([
        'a' => static function (string $workdir) use ($propertyId, $account, $firstToken): string {
            engineIdentityRendezvous($workdir, 'a', 'b', $account);

            return app(IdentifySignalIdentity::class)->handle(TrackedProperty::query()->findOrFail($propertyId), [
                'anonymous_id' => 'first-device', 'external_id' => $account, 'consent_token' => $firstToken,
            ])->id;
        },
        'b' => static function (string $workdir) use ($propertyId, $account, $secondToken): bool {
            engineIdentityRendezvous($workdir, 'b', 'a', $account);

            try {
                app(IdentifySignalIdentity::class)->handle(TrackedProperty::query()->findOrFail($propertyId), [
                    'anonymous_id' => 'second-device', 'external_id' => $account, 'consent_token' => $secondToken,
                ]);
            } catch (SignalConsentDenied) {
                return true;
            }

            return false;
        },
    ]);

    $identity = $property->identities()->sole();
    expect($results['b'])->toBeTrue()
        ->and($identity->id)->toBe($results['a'])
        ->and($identity->consent_id)->toBe($firstGrant->id)
        ->and($identity->anonymous_id)->toBe('first-device')
        ->and($identity->anonymous_aliases ?? [])->toBe([])
        ->and($property->identities()->where('consent_id', $secondGrant->id)->count())->toBe(0);
});

it('serializes explicit same-grant merges of an established anonymous identity', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Explicit identity merge race');
    $propertyId = $property->id;
    $token = app(ManageSignalConsent::class)->grant($propertyId, 'merge-race-subject', ['analytics', 'identity_linkage'], CarbonImmutable::now()->addDay());
    $account = app(IdentityLinkAdministration::class)->link($propertyId, 'merge-race-subject', $token, 'merge-race-account', 'first-device');
    app(IdentifySignalIdentity::class)->handle($property, ['anonymous_id' => 'second-device', 'consent_token' => $token]);

    $results = EngineRace::run([
        'first' => static fn (): string => app(IdentityLinkAdministration::class)->link($propertyId, 'merge-race-subject', $token, 'merge-race-account', 'second-device'),
        'second' => static fn (): string => app(IdentityLinkAdministration::class)->link($propertyId, 'merge-race-subject', $token, 'merge-race-account', 'second-device'),
    ]);

    expect($results['first'])->toBe($account)
        ->and($results['second'])->toBe($account)
        ->and(SignalIdentity::query()->where('tracked_property_id', $propertyId)->count())->toBe(1)
        ->and(SignalIdentity::query()->findOrFail($account)->anonymous_aliases)->toBe(['second-device']);
});

it('associates independently authorized grants concurrently without merging their identities', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Independent device race');
    $propertyId = $property->id;
    $consents = app(ManageSignalConsent::class);
    $first = $consents->grant($propertyId, 'independent-first', ['analytics', 'identity_linkage'], CarbonImmutable::now()->addDay());
    $second = $consents->grant($propertyId, 'independent-second', ['analytics', 'identity_linkage'], CarbonImmutable::now()->addDay());

    $results = EngineRace::run([
        'first' => static fn (): string => app(IdentityLinkAdministration::class)->link($propertyId, 'independent-first', $first, 'shared-account', 'first-device'),
        'second' => static fn (): string => app(IdentityLinkAdministration::class)->link($propertyId, 'independent-second', $second, 'shared-account', 'second-device'),
    ]);

    expect($results['first'])->not->toBe($results['second'])
        ->and(SignalIdentity::query()->where('tracked_property_id', $propertyId)->where('external_id', 'shared-account')->count())->toBe(2);

    $consents->withdraw($propertyId, 'independent-first');
    expect(SignalIdentity::query()->findOrFail($results['first'])->external_id)->toBeNull()
        ->and(SignalIdentity::query()->findOrFail($results['second'])->external_id)->toBe('shared-account');
});
