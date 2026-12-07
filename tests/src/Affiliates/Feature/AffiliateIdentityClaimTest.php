<?php

declare(strict_types=1);

use AIArmada\Affiliates\Exceptions\SealedIdentityException;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadAffiliateActivityMetrics;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadAttributions;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadTouchpoints;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadTrackingLinks;
use AIArmada\Affiliates\Features\Identity\Actions\ClaimAffiliateIdentity;
use AIArmada\Affiliates\Features\Identity\Actions\CreateGlobalAffiliateIdentity;
use AIArmada\Affiliates\Features\Identity\Actions\IssueActivityCredential;
use AIArmada\Affiliates\Features\Identity\Actions\IssueOwnershipCapability;
use AIArmada\Affiliates\Features\Identity\Actions\RevalidateIdentitySeal;
use AIArmada\Affiliates\Features\Identity\Actions\RevokeAffiliateActivityCredentials;
use AIArmada\Affiliates\Features\Identity\Actions\RevokeAffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Actions\TouchActivityCredential;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Api\GlobalAffiliateIdentityData;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateOwnershipCapability;
use AIArmada\Affiliates\Features\Identity\Queries\ReadAffiliateIdentitiesByMetadata;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

function identityTestAffiliate(string $code): Affiliate
{
    return createTestAffiliate(['code' => $code, 'purpose' => 'host_internal_only']);
}

/** @return array{0: string, 1: string} */
function identityTestClaimant(): array
{
    $user = User::query()->create([
        'name' => 'Identity Claimant',
        'email' => 'identity-claimant-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    return [$user->getMorphClass(), (string) $user->getKey()];
}

test('activity credential issuance stores a hashed verifier with expiry', function (): void {
    $affiliate = identityTestAffiliate('IDENT-CRED');

    $issued = app(IssueActivityCredential::class)->run($affiliate, ['ttl_days' => 30]);

    expect($issued['credential'])->toBeInstanceOf(AffiliateCredential::class)
        ->and($issued['plaintext_secret'])->toBeString()
        ->and($issued['credential']->verifier_hash)->not->toBe($issued['plaintext_secret'])
        ->and($issued['credential']->verifier_hash)->toBe(hash('sha256', $issued['plaintext_secret']))
        ->and($issued['credential']->expires_at)->not->toBeNull();

    $again = app(IssueActivityCredential::class)->run($affiliate);

    expect($again['credential']->getKey())->not->toBe($issued['credential']->getKey())
        ->and($again['plaintext_secret'])->not->toBe($issued['plaintext_secret']);
});

test('ownership capability reuse never reissues proof while active', function (): void {
    $affiliate = identityTestAffiliate('IDENT-CAP');

    app(IssueOwnershipCapability::class)->run($affiliate);

    expect(fn () => app(IssueOwnershipCapability::class)->run($affiliate))
        ->toThrow(InvalidArgumentException::class, 'active ownership capability');
});

test('claim with verifier and caller assertion creates a single active claim', function (): void {
    $affiliate = identityTestAffiliate('IDENT-CLAIM');
    [$type, $id] = identityTestClaimant();

    $capability = app(IssueOwnershipCapability::class)->run($affiliate);

    $claim = app(ClaimAffiliateIdentity::class)->run(
        $capability['plaintext_secret'],
        $type,
        $id,
        true,
    );

    expect($claim)->toBeInstanceOf(AffiliateClaim::class)
        ->and($claim->status)->toBe('active')
        ->and((string) $claim->affiliate_id)->toBe((string) $affiliate->getKey())
        ->and($claim->claimant_type)->toBe($type)
        ->and((string) $claim->claimant_id)->toBe((string) $id);
});

test('false caller assertion throws before any proof is processed', function (): void {
    $affiliate = identityTestAffiliate('IDENT-NOASSERT');
    [$type, $id] = identityTestClaimant();

    $capability = app(IssueOwnershipCapability::class)->run($affiliate);

    expect(fn () => app(ClaimAffiliateIdentity::class)->run(
        $capability['plaintext_secret'],
        $type,
        $id,
        false,
    ))->toThrow(InvalidArgumentException::class, 'authorization');

    expect(AffiliateClaim::query()->where('affiliate_id', $affiliate->getKey())->count())->toBe(0);
});

test('same claimant re-claim is idempotent while another claimant is sealed', function (): void {
    $affiliate = identityTestAffiliate('IDENT-IDEM');
    [$type, $id] = identityTestClaimant();
    [$otherType, $otherId] = identityTestClaimant();

    $capability = app(IssueOwnershipCapability::class)->run($affiliate);
    $first = app(ClaimAffiliateIdentity::class)->run($capability['plaintext_secret'], $type, $id, true);

    $replay = app(ClaimAffiliateIdentity::class)->run($capability['plaintext_secret'], $type, $id, true);

    expect($replay->getKey())->toBe($first->getKey())
        ->and(AffiliateClaim::query()->where('affiliate_id', $affiliate->getKey())->count())->toBe(1);

    expect(fn () => app(ClaimAffiliateIdentity::class)->run($capability['plaintext_secret'], $otherType, $otherId, true))
        ->toThrow(SealedIdentityException::class);
});

test('revoke preserves the row and blocks re-claim even by the same claimant', function (): void {
    $affiliate = identityTestAffiliate('IDENT-REVOKE');
    [$type, $id] = identityTestClaimant();

    $capability = app(IssueOwnershipCapability::class)->run($affiliate);
    $claim = app(ClaimAffiliateIdentity::class)->run($capability['plaintext_secret'], $type, $id, true);

    app(RevokeAffiliateClaim::class)->run($claim->refresh());

    $stored = AffiliateClaim::query()->whereKey($claim->getKey())->firstOrFail();

    expect($stored->status)->toBe('revoked')
        ->and($stored->revoked_at)->not->toBeNull();

    expect(fn () => app(ClaimAffiliateIdentity::class)->run($capability['plaintext_secret'], $type, $id, true))
        ->toThrow(SealedIdentityException::class);
});

test('seal covers the claimed pair while a fresh identity stays usable', function (): void {
    $affiliate = identityTestAffiliate('IDENT-SEAL');
    [$type, $id] = identityTestClaimant();

    $issued = app(IssueActivityCredential::class)->run($affiliate);
    $capability = app(IssueOwnershipCapability::class)->run($affiliate);
    app(ClaimAffiliateIdentity::class)->run($capability['plaintext_secret'], $type, $id, true);

    expect(fn () => DB::transaction(function () use ($affiliate, $issued): void {
        $locked = Affiliate::query()->lockForUpdate()->findOrFail($affiliate->getKey());
        $credential = AffiliateCredential::query()->lockForUpdate()->findOrFail($issued['credential']->getKey());

        app(RevalidateIdentitySeal::class)->run($locked, $credential);
    }))->toThrow(SealedIdentityException::class);

    $fresh = identityTestAffiliate('IDENT-SEAL-FRESH');
    $freshIssued = app(IssueActivityCredential::class)->run($fresh);

    DB::transaction(function () use ($fresh, $freshIssued): void {
        $locked = Affiliate::query()->lockForUpdate()->findOrFail($fresh->getKey());
        $credential = AffiliateCredential::query()->lockForUpdate()->findOrFail($freshIssued['credential']->getKey());

        app(RevalidateIdentitySeal::class)->run($locked, $credential);
    });
});

test('expired and consumed capabilities are rejected without sealing', function (): void {
    $affiliate = identityTestAffiliate('IDENT-EXP');
    [$type, $id] = identityTestClaimant();

    $expired = app(IssueOwnershipCapability::class)->run($affiliate, [
        'expires_at' => CarbonImmutable::now()->subMinute(),
    ]);

    expect(fn () => app(ClaimAffiliateIdentity::class)->run($expired['plaintext_secret'], $type, $id, true))
        ->toThrow(InvalidArgumentException::class, 'expired');

    $affiliate2 = identityTestAffiliate('IDENT-EXP-2');
    $capability = app(IssueOwnershipCapability::class)->run($affiliate2);
    app(ClaimAffiliateIdentity::class)->run($capability['plaintext_secret'], $type, $id, true);

    expect(AffiliateOwnershipCapability::query()->where('affiliate_id', $affiliate2->getKey())->firstOrFail()->consumed_at)
        ->not->toBeNull();
});

test('the affiliate identity seal is permanent after claim revocation', function (): void {
    $affiliate = identityTestAffiliate('IDENT-PERMANENT-SEAL');
    [$type, $id] = identityTestClaimant();
    $capability = app(IssueOwnershipCapability::class)->run($affiliate);
    $claim = app(ClaimAffiliateIdentity::class)->run($capability['plaintext_secret'], $type, $id, true);
    $seal = $affiliate->refresh()->identity_sealed_at;

    expect($seal)->toBeInstanceOf(CarbonImmutable::class)
        ->and($seal->toDateTimeString())->toBe($claim->claimed_at->toDateTimeString());

    app(RevokeAffiliateClaim::class)->run($claim);

    expect($affiliate->refresh()->identity_sealed_at->equalTo($seal))->toBeTrue();
    expect(fn () => $affiliate->forceFill(['identity_sealed_at' => null])->save())
        ->toThrow(LogicException::class, 'identity seal is permanent');
});

test('claim rolls back when any identity transition is vetoed', function (string $model): void {
    $affiliate = identityTestAffiliate('IDENT-VETO');
    [$type, $id] = identityTestClaimant();
    $credential = app(IssueActivityCredential::class)->run($affiliate);
    $capability = app(IssueOwnershipCapability::class)->run($affiliate);

    Event::listen('eloquent.saving: ' . $model, static fn (): bool => false);

    expect(fn () => app(ClaimAffiliateIdentity::class)->run($capability['plaintext_secret'], $type, $id, true))
        ->toThrow(RuntimeException::class);

    expect($affiliate->refresh()->identity_sealed_at)->toBeNull()
        ->and(AffiliateClaim::query()->where('affiliate_id', $affiliate->getKey())->exists())->toBeFalse()
        ->and($capability['capability']->refresh()->status)->toBe('active')
        ->and($capability['capability']->consumed_at)->toBeNull()
        ->and($credential['credential']->refresh()->status)->toBe('active')
        ->and($credential['credential']->revoked_at)->toBeNull();
})->with([Affiliate::class, AffiliateClaim::class, AffiliateOwnershipCapability::class]);

test('a superseded ownership capability cannot replay a successful claim', function (): void {
    $affiliate = identityTestAffiliate('IDENT-SUPERSEDED');
    [$type, $id] = identityTestClaimant();
    $expired = app(IssueOwnershipCapability::class)->run($affiliate, [
        'expires_at' => CarbonImmutable::now()->subMinute(),
    ]);
    $valid = app(IssueOwnershipCapability::class)->run($affiliate);
    $claim = app(ClaimAffiliateIdentity::class)->run($valid['plaintext_secret'], $type, $id, true);

    expect(fn () => app(ClaimAffiliateIdentity::class)->run($expired['plaintext_secret'], $type, $id, true))
        ->toThrow(SealedIdentityException::class);

    expect(app(ClaimAffiliateIdentity::class)->run($valid['plaintext_secret'], $type, $id, true)->getKey())
        ->toBe($claim->getKey())
        ->and(AffiliateClaim::query()->where('affiliate_id', $affiliate->getKey())->count())->toBe(1);
});

test('global non-commercial identity issues separate proofs atomically', function (): void {
    $data = new GlobalAffiliateIdentityData('IDENT-GLOBAL', 'Public Identity', 'internal_activity', ['kind' => 'anonymous'], 7, 14);

    $issued = OwnerContext::withOwner(null, fn () => app(CreateGlobalAffiliateIdentity::class)->handle($data));

    $affiliate = Affiliate::query()->globalOnly()->findOrFail($issued->affiliateId);
    expect($affiliate->owner_type)->toBeNull()
        ->and($affiliate->owner_id)->toBeNull()
        ->and($affiliate->commission_rate)->toBe(0)
        ->and($affiliate->purpose)->toBe('internal_activity')
        ->and($issued->activityCredential->plaintextSecret)->not->toBe($issued->ownershipCapability->plaintextSecret)
        ->and(AffiliateCredential::query()->where('affiliate_id', $issued->affiliateId)->count())->toBe(1)
        ->and(AffiliateOwnershipCapability::query()->where('affiliate_id', $issued->affiliateId)->count())->toBe(1);

    $credential = AffiliateCredential::query()->findOrFail($issued->activityCredential->id);
    expect(OwnerContext::withOwner(null, fn () => app(TouchActivityCredential::class)->handle($issued->affiliateId, $issued->activityCredential->plaintextSecret)))
        ->toBeTrue()
        ->and($credential->refresh()->last_used_at)->not->toBeNull()
        ->and(OwnerContext::withOwner(null, fn () => app(TouchActivityCredential::class)->handle($issued->affiliateId, $issued->ownershipCapability->plaintextSecret)))
        ->toBeFalse();

    [$type, $id] = identityTestClaimant();
    OwnerContext::withOwner(null, fn () => app(ClaimAffiliateIdentity::class)->run($issued->ownershipCapability->plaintextSecret, $type, $id, true));

    expect(OwnerContext::withOwner(null, fn () => app(TouchActivityCredential::class)->handle($issued->affiliateId, $issued->activityCredential->plaintextSecret)))
        ->toBeFalse();
});

test('global identity creation refuses ambient owner and rolls back on proof veto', function (): void {
    $data = new GlobalAffiliateIdentityData('IDENT-GLOBAL-VETO', 'Public Identity', 'internal_activity', ['kind' => 'anonymous'], 7, 14);
    [$type, $id] = identityTestClaimant();
    $owner = OwnerContext::fromTypeAndIdOrFail($type, $id);

    expect(fn () => OwnerContext::withOwner($owner, fn () => app(CreateGlobalAffiliateIdentity::class)->handle($data)))
        ->toThrow(InvalidArgumentException::class);

    Event::listen('eloquent.saving: ' . AffiliateOwnershipCapability::class, static fn (): bool => false);

    expect(fn () => OwnerContext::withOwner(null, fn () => app(CreateGlobalAffiliateIdentity::class)->handle($data)))
        ->toThrow(RuntimeException::class)
        ->and(Affiliate::query()->globalOnly()->where('code', $data->code)->exists())->toBeFalse()
        ->and(AffiliateCredential::query()->count())->toBe(0)
        ->and(AffiliateOwnershipCapability::query()->count())->toBe(0);
});

test('activity revocation preserves proof history and requires the exact affiliate reference', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $issued = app(CreateGlobalAffiliateIdentity::class)->handle(new GlobalAffiliateIdentityData(
            'IDENT-DISARM',
            'Identity Disarm',
            'internal_activity',
            ['kind' => 'anonymous'],
            7,
            14,
        ));
        $affiliate = Affiliate::query()->globalOnly()->findOrFail($issued->affiliateId);
        $action = app(RevokeAffiliateActivityCredentials::class);
        $credential = AffiliateCredential::query()->findOrFail($issued->activityCredential->id);

        expect(fn () => $action->handle(new AffiliateLifecycleReference($issued->affiliateId, 'foreign', 'foreign')))
            ->toThrow(AuthorizationException::class)
            ->and($credential->refresh()->status)->toBe('active');

        $action->handle($affiliate->lifecycleReference());
        $revokedAt = $credential->refresh()->revoked_at;
        expect($credential->status)->toBe('revoked')
            ->and($revokedAt)->not->toBeNull()
            ->and(AffiliateOwnershipCapability::query()->findOrFail($issued->ownershipCapability->id)->status)->toBe('active');

        $action->handle($affiliate->lifecycleReference());
        expect($credential->refresh()->revoked_at?->equalTo($revokedAt))->toBeTrue();
    });
});

test('metadata identity reads exclude foreign and revoked claims even with owner scoping disabled', function (): void {
    [$type, $id] = identityTestClaimant();
    [$otherType, $otherId] = identityTestClaimant();
    $owner = OwnerContext::fromTypeAndIdOrFail($type, $id);
    $other = OwnerContext::fromTypeAndIdOrFail($otherType, $otherId);
    $metadata = ['profile_kind' => 'example', 'selected' => true];

    $createOwned = function (User $identity, string $code) use ($metadata): Affiliate {
        return OwnerContext::withOwner($identity, function () use ($identity, $code, $metadata): Affiliate {
            $affiliate = new Affiliate([
                'code' => $code,
                'name' => 'Test Affiliate',
                'status' => 'active',
                'commission_type' => 'percentage',
                'commission_rate' => 1000,
                'currency' => 'USD',
                'metadata' => $metadata,
            ]);
            $affiliate->assignOwner($identity);
            $affiliate->saveOrFail();

            return $affiliate;
        });
    };

    expect($owner)->toBeInstanceOf(User::class)
        ->and($other)->toBeInstanceOf(User::class);

    $owned = $createOwned($owner, 'MARKED-OWNER');
    $foreign = $createOwned($other, 'MARKED-FOREIGN');

    expect($owned->belongsToOwner($owner))->toBeTrue()
        ->and($foreign->belongsToOwner($other))->toBeTrue();

    [$guest, $revoked] = OwnerContext::withOwner(null, function () use ($metadata, $type, $id, $otherType, $otherId): array {
        $guests = [];

        foreach (['MARKED-CLAIMED', 'MARKED-REVOKED', 'MARKED-OTHER', 'UNMARKED-CLAIMED'] as $code) {
            $affiliate = createTestAffiliate([
                'code' => $code,
                'metadata' => $code === 'UNMARKED-CLAIMED' ? ['selected' => false] : $metadata,
            ]);
            $proof = app(IssueOwnershipCapability::class)->run($affiliate);
            $claim = app(ClaimAffiliateIdentity::class)->run(
                $proof['plaintext_secret'],
                $code === 'MARKED-OTHER' ? $otherType : $type,
                $code === 'MARKED-OTHER' ? $otherId : $id,
                true,
            );

            if ($code === 'MARKED-REVOKED') {
                app(RevokeAffiliateClaim::class)->run($claim);
            }

            $guests[] = $affiliate;
        }

        return [$guests[0], $guests[1]];
    });

    $at = CarbonImmutable::now('UTC');
    $table = (new AffiliateTouchpoint)->getTable();
    $ids = [(string) $owned->getKey(), (string) $foreign->getKey(), (string) $guest->getKey(), (string) $revoked->getKey()];

    foreach ([[$owned, $type, $id], [$foreign, $otherType, $otherId], [$guest, null, null], [$revoked, null, null], [$owned, $otherType, $otherId]] as [$affiliate, $factType, $factOwner]) {
        DB::table($table)->insert([
            'id' => (string) Str::uuid(),
            'affiliate_attribution_id' => (string) Str::uuid(),
            'affiliate_id' => $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'touchpoint_type' => 'visit',
            'visitor_key' => 'visitor-' . $affiliate->code,
            'owner_type' => $factType,
            'owner_id' => $factOwner,
            'touched_at' => $at,
        ]);
    }

    $enabled = config('affiliates.owner.enabled');
    config(['affiliates.owner.enabled' => false]);

    try {
        $reader = app(ReadAffiliateIdentitiesByMetadata::class);

        expect(fn () => OwnerContext::withOwner($owner, fn () => $reader->activeGlobalClaimIdsForType($type, $metadata)))
            ->toThrow(AuthorizationException::class);
        $claimIds = OwnerContext::withOwner(null, fn () => $reader->activeGlobalClaimIdsForType($type, $metadata)->pluck('id'));
        expect($claimIds)->toHaveCount(2);

        expect($reader->firstOwnedId($owner, $metadata))->toBe((string) $owned->getKey())
            ->and($reader->activeGlobalIdsForClaimant($owner, $metadata))->toBe([(string) $guest->getKey()])
            ->and($reader->activeGlobalIdsForClaimant($owner, ['selected' => false]))->toHaveCount(1)
            ->and($reader->activeGlobalIdsForClaimant($other, $metadata))->toHaveCount(1)
            ->and($reader->activeGlobalIdsForClaimant($owner, $metadata))->not->toContain((string) $revoked->getKey());

        expect(fn () => OwnerContext::withOwner($owner, fn () => $reader->globalIdsMatchingMetadata([$metadata])))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => OwnerContext::withOwner(null, fn () => $reader->globalIdsMatchingMetadata([])))
            ->toThrow(InvalidArgumentException::class);

        $selected = OwnerContext::withOwner(null, fn (): array => $reader->globalIdsMatchingMetadata([$metadata]));
        $profiles = OwnerContext::withOwner(null, fn (): array => $reader->globalReportingIdentities($selected, [$metadata]));

        expect($selected)->toHaveCount(5)
            ->and($profiles)->toHaveCount(5)
            ->and($profiles[$owned->id]->reference->ownerId)->toBe($id)
            ->and($profiles[$guest->id]->reference->ownerId)->toBeNull();

        $metrics = app(ReadAffiliateActivityMetrics::class);
        $read = fn (): array => [
            $metrics->touchpointCounts($ids, $at->subDay(), $at->addDay()),
            $metrics->distinctVisitors($ids, $at->subDay(), $at->addDay()),
        ];

        $touchpoints = app(ReadTouchpoints::class);
        expect(fn () => OwnerContext::withOwner($owner, fn () => $touchpoints->globalSelected('visit', [$metadata])->count()))
            ->toThrow(AuthorizationException::class)
            ->and(OwnerContext::withOwner(null, fn () => $touchpoints->globalSelected('visit', [$metadata])->count()))->toBe(4);

        expect(OwnerContext::withOwner($owner, $read))->toBe([['visit' => 2], 2])
            ->and(OwnerContext::withOwner($other, $read))->toBe([['visit' => 1], 1])
            ->and(OwnerContext::withOwner(null, $read))->toBe([['visit' => 4], 4]);
    } finally {
        config(['affiliates.owner.enabled' => $enabled]);
    }
});

test('global token and landing reads require explicit authority and exact profile provenance', function (): void {
    [$type, $id] = identityTestClaimant();
    [$otherType, $otherId] = identityTestClaimant();
    $owner = OwnerContext::fromTypeAndIdOrFail($type, $id);
    $metadata = ['selected' => true];
    $affiliate = OwnerContext::withOwner($owner, function () use ($owner, $metadata): Affiliate {
        $profile = new Affiliate([
            'code' => 'TOKEN-OWNED',
            'name' => 'Test Affiliate',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'USD',
            'metadata' => $metadata,
        ]);
        $profile->assignOwner($owner);
        $profile->saveOrFail();

        return $profile;
    });
    $unmarked = OwnerContext::withOwner(null, fn (): Affiliate => createTestAffiliate(['code' => 'TOKEN-UNMARKED']));
    $linkTable = (new AffiliateLink)->getTable();
    $landingTable = (new AffiliateAttribution)->getTable();
    $linkId = (string) Str::uuid();

    foreach ([[$affiliate, $linkId, 'marked-token'], [$unmarked, (string) Str::uuid(), 'other-token']] as [$profile, $key, $token]) {
        DB::table($linkTable)->insert([
            'id' => $key,
            'affiliate_id' => $profile->getKey(),
            'destination_url' => 'https://example.test/destination',
            'tracking_url' => 'https://example.test/' . $token,
            'custom_slug' => $token,
        ]);
    }

    $landingId = (string) Str::uuid();
    $forgedId = (string) Str::uuid();

    foreach ([[$landingId, $type, $id], [$forgedId, $otherType, $otherId]] as [$key, $factType, $factOwner]) {
        DB::table($landingTable)->insert([
            'id' => $key,
            'affiliate_id' => $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'affiliate_link_id' => $linkId,
            'attribution_type' => 'landing',
            'visitor_key' => 'exact-browser',
            'owner_type' => $factType,
            'owner_id' => $factOwner,
        ]);
    }

    $links = app(ReadTrackingLinks::class);
    $landings = app(ReadAttributions::class);
    $enabled = config('affiliates.owner.enabled');
    config(['affiliates.owner.enabled' => false]);

    try {
        expect(fn () => OwnerContext::withOwner($owner, fn () => $links->findByGlobalToken('marked-token', [$metadata])))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => OwnerContext::withOwner($owner, fn () => $landings->findBrowserLanding($landingId, 'exact-browser', [$metadata])))
            ->toThrow(AuthorizationException::class);

        OwnerContext::withOwner(null, function () use ($links, $landings, $metadata, $linkId, $landingId, $forgedId): void {
            expect($links->findByGlobalToken('marked-token', [$metadata])?->getKey())->toBe($linkId)
                ->and($links->findByGlobalToken('other-token', [$metadata]))->toBeNull()
                ->and($links->findByGlobalId($linkId, [$metadata])?->getKey())->toBe($linkId)
                ->and($links->findByGlobalId($linkId, [['selected' => false]]))->toBeNull()
                ->and($links->tokenExistsGlobally('other-token'))->toBeTrue()
                ->and($links->tokenExistsGlobally('missing-token'))->toBeFalse()
                ->and($landings->findBrowserLanding($landingId, 'exact-browser', [$metadata])?->getKey())->toBe($landingId)
                ->and($landings->findBrowserLanding($landingId, 'other-browser', [$metadata]))->toBeNull()
                ->and($landings->findSelectedLanding($landingId, $linkId, [$metadata])?->getKey())->toBe($landingId)
                ->and($landings->findSelectedLanding($landingId, (string) Str::uuid(), [$metadata]))->toBeNull()
                ->and($landings->findSelectedLanding($forgedId, $linkId, [$metadata]))->toBeNull()
                ->and($landings->findBrowserLanding($forgedId, 'exact-browser', [$metadata]))->toBeNull()
                ->and($landings->findBrowserLanding($landingId, 'exact-browser', [['selected' => false]]))->toBeNull();

            DB::transaction(function () use ($landings, $landingId, $forgedId, $metadata): void {
                expect($landings->lockPersistedLanding($landingId, [$metadata])?->getKey())->toBe($landingId)
                    ->and($landings->lockPersistedLanding($forgedId, [$metadata]))->toBeNull();
            });
        });
    } finally {
        config(['affiliates.owner.enabled' => $enabled]);
    }
});
