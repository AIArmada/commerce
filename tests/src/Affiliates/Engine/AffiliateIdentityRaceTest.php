<?php

declare(strict_types=1);

use AIArmada\Affiliates\Exceptions\SealedIdentityException;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Actions\ClaimAffiliateIdentity;
use AIArmada\Affiliates\Features\Identity\Actions\CreateGlobalAffiliateIdentity;
use AIArmada\Affiliates\Features\Identity\Actions\IssueActivityCredential;
use AIArmada\Affiliates\Features\Identity\Actions\IssueOwnershipCapability;
use AIArmada\Affiliates\Features\Identity\Actions\RevalidateIdentitySeal;
use AIArmada\Affiliates\Features\Identity\Actions\TouchActivityCredential;
use AIArmada\Affiliates\Features\Identity\Api\GlobalAffiliateIdentityData;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EngineRace;

function raceIdentityAffiliate(string $code): Affiliate
{
    return Affiliate::query()->create([
        'code' => $code,
        'name' => 'Race Affiliate',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 0,
        'currency' => 'USD',
        'purpose' => 'host_internal_only',
    ]);
}

function raceIdentityClaimant(string $email): array
{
    $user = User::query()->create([
        'name' => 'Race Claimant',
        'email' => $email,
        'password' => 'secret',
    ]);

    return [$user->getMorphClass(), (string) $user->getKey()];
}

test('concurrent claims on one capability seal to a single claim row', function (): void {
    $this->useEngine();

    $affiliate = raceIdentityAffiliate('RACE-CLAIM-' . Str::upper(Str::random(8)));
    [$typeA, $idA] = raceIdentityClaimant('race-a-' . uniqid() . '@example.com');
    [$typeB, $idB] = raceIdentityClaimant('race-b-' . uniqid() . '@example.com');

    $capability = app(IssueOwnershipCapability::class)->run($affiliate);
    $verifier = $capability['plaintext_secret'];
    $affiliateId = (string) $affiliate->getKey();

    $results = EngineRace::run([
        'claimer_a' => fn (): array => claimerAttempt($verifier, $typeA, $idA),
        'claimer_b' => fn (): array => claimerAttempt($verifier, $typeB, $idB),
    ]);

    $claimed = collect($results)->where('claimed', true)->count();

    expect($claimed)->toBe(1)
        ->and(AffiliateClaim::query()->where('affiliate_id', $affiliateId)->count())->toBe(1);
});

function claimerAttempt(string $verifier, string $type, string $id): array
{
    try {
        app(ClaimAffiliateIdentity::class)->run($verifier, $type, $id, true);

        return ['claimed' => true, 'sealed' => false];
    } catch (SealedIdentityException) {
        return ['claimed' => false, 'sealed' => true];
    }
}

test('activity write racing a committing claim is sealed at revalidation', function (): void {
    $this->useEngine();

    $affiliate = raceIdentityAffiliate('RACE-SEAL-' . Str::upper(Str::random(8)));
    [$type, $id] = raceIdentityClaimant('race-seal-' . uniqid() . '@example.com');

    $issued = app(IssueActivityCredential::class)->run($affiliate);
    $capability = app(IssueOwnershipCapability::class)->run($affiliate);
    $verifier = $capability['plaintext_secret'];
    $affiliateId = (string) $affiliate->getKey();
    $credentialId = (string) $issued['credential']->getKey();

    $results = EngineRace::run([
        'claimer' => function () use ($verifier, $type, $id): array {
            app(ClaimAffiliateIdentity::class)->run($verifier, $type, $id, true);

            return ['claimed' => true];
        },
        'writer' => function () use ($affiliateId, $credentialId): array {
            sleep(3);

            try {
                DB::transaction(function () use ($affiliateId, $credentialId): void {
                    $lockedAffiliate = Affiliate::query()->lockForUpdate()->findOrFail($affiliateId);
                    $credential = AffiliateCredential::query()->lockForUpdate()->findOrFail($credentialId);

                    app(RevalidateIdentitySeal::class)->run($lockedAffiliate, $credential);
                });

                return ['sealed' => false];
            } catch (SealedIdentityException) {
                return ['sealed' => true];
            }
        },
    ]);

    expect($results['claimer'])->toBe(['claimed' => true])
        ->and($results['writer'])->toBe(['sealed' => true]);
});

test('repeatable read activity retries after a concurrent identity claim', function (): void {
    $this->useEngine();

    $affiliate = raceIdentityAffiliate('RACE-SNAPSHOT-' . Str::upper(Str::random(8)));
    [$type, $id] = raceIdentityClaimant('race-snapshot-' . uniqid() . '@example.com');
    $capability = app(IssueOwnershipCapability::class)->run($affiliate);
    $connectionName = DB::getDefaultConnection();
    $claimerConnection = 'affiliates_snapshot_claimer';
    config(['database.connections.' . $claimerConnection => config('database.connections.' . $connectionName)]);
    $writer = DB::connection($connectionName);
    $issued = app(IssueActivityCredential::class)->run($affiliate);
    $writer->beginTransaction();

    try {
        $writer->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        expect(AffiliateClaim::query()->where('affiliate_id', $affiliate->getKey())->exists())->toBeFalse();
        DB::setDefaultConnection($claimerConnection);
        app(ClaimAffiliateIdentity::class)->run($capability['plaintext_secret'], $type, $id, true);
        DB::setDefaultConnection($connectionName);

        $failure = null;

        try {
            $lockedAffiliate = Affiliate::query()->lockForUpdate()->findOrFail($affiliate->getKey());
            $credential = AffiliateCredential::query()->lockForUpdate()->findOrFail($issued['credential']->getKey());
            app(RevalidateIdentitySeal::class)->run($lockedAffiliate, $credential);
            $lockedAffiliate->forceFill(['metadata' => ['late_activity' => true]])->save();
            $writer->commit();
        } catch (QueryException $exception) {
            $failure = $exception;
        }

        expect($failure)->toBeInstanceOf(QueryException::class)
            ->and((string) $failure->getCode())->toBe('40001');
    } finally {
        if ($writer->transactionLevel() > 0) {
            $writer->rollBack();
        }

        DB::setDefaultConnection($connectionName);
        DB::purge($claimerConnection);
    }

    expect($affiliate->fresh()->metadata['late_activity'] ?? false)->toBeFalse();

    expect(fn () => DB::transaction(function () use ($affiliate): void {
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $issued = app(IssueActivityCredential::class)->run($affiliate);
        $lockedAffiliate = Affiliate::query()->lockForUpdate()->findOrFail($affiliate->getKey());
        $credential = AffiliateCredential::query()->lockForUpdate()->findOrFail($issued['credential']->getKey());
        app(RevalidateIdentitySeal::class)->run($lockedAffiliate, $credential);
    }))->toThrow(SealedIdentityException::class);
});

test('credential activity and claim serialize in either lock order', function (bool $claimFirst): void {
    $this->useEngine();

    $issued = OwnerContext::withOwner(null, fn () => app(CreateGlobalAffiliateIdentity::class)->handle(new GlobalAffiliateIdentityData(
        'RACE-ORDER-' . Str::upper(Str::random(8)),
        'Race Identity',
        'internal_activity',
        ['kind' => 'anonymous'],
        7,
        14,
    )));
    [$type, $id] = raceIdentityClaimant('race-order-' . uniqid() . '@example.com');
    $touch = fn (): bool => OwnerContext::withOwner(null, fn (): bool => app(TouchActivityCredential::class)->handle(
        $issued->affiliateId,
        $issued->activityCredential->plaintextSecret,
    ));
    $claim = fn (): string => OwnerContext::withOwner(null, fn (): string => (string) app(ClaimAffiliateIdentity::class)->handle(
        $issued->ownershipCapability->plaintextSecret,
        $type,
        $id,
        true,
    )->getKey());
    $await = static function (string $path): void {
        $deadline = microtime(true) + 15;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Identity race barrier timed out.');
            }

            usleep(1000);
        }
    };

    $first = $claimFirst ? $claim : $touch;
    $second = $claimFirst ? $touch : $claim;

    $results = EngineRace::run([
        'first' => function (string $workdir) use ($first, $await, $issued): string | bool {
            return OwnerContext::withOwner(null, fn (): string | bool => DB::transaction(function () use ($workdir, $first, $await, $issued): string | bool {
                Affiliate::query()->globalOnly()->whereKey($issued->affiliateId)->lockForUpdate()->firstOrFail();
                file_put_contents($workdir . '/locked', '1');
                $await($workdir . '/contender');

                return $first();
            }));
        },
        'second' => function (string $workdir) use ($second, $await): string | bool {
            $await($workdir . '/locked');
            file_put_contents($workdir . '/contender', '1');

            return $second();
        },
    ]);

    $credential = AffiliateCredential::query()->globalOnly()->findOrFail($issued->activityCredential->id);
    $storedClaim = AffiliateClaim::query()->globalOnly()->where('affiliate_id', $issued->affiliateId)->sole();

    expect($results[$claimFirst ? 'first' : 'second'])->toBe((string) $storedClaim->getKey())
        ->and($results[$claimFirst ? 'second' : 'first'])->toBe(! $claimFirst)
        ->and($credential->status)->toBe('revoked')
        ->and($credential->revoked_at)->not->toBeNull()
        ->and($credential->last_used_at !== null)->toBe(! $claimFirst)
        ->and($touch())->toBeFalse();
})->with([
    'claim first' => true,
    'activity first' => false,
]);

test('concurrent exact commercial postings serialize before mutable allocation', function (): void {
    $this->useEngine();
    config([
        'affiliates.accounting.single_payer_reference' => 'test-payer',
        'affiliates.fraud.enabled' => false,
        'affiliates.events.dispatch_conversion' => false,
        'affiliates.events.dispatch_webhooks' => false,
        'affiliates.commissions.auto_approve' => false,
        'affiliates.payouts.multi_level.enabled' => false,
    ]);
    $affiliate = Affiliate::create([
        'code' => 'RACE-POSTING-' . Str::upper(Str::random(8)),
        'name' => 'Posting Race',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
    $payload = [
        'affiliate_id' => $affiliate->id,
        'external_reference' => 'RACE-POSTING-' . Str::uuid(),
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ];

    $post = fn (): ?string => app(CartConversionRecording::class)->recordForOrderPayload($payload)?->id;
    $results = EngineRace::run([
        'first' => fn (): ?string => $post(),
        'second' => fn (): ?string => $post(),
    ]);

    $conversion = AffiliateConversion::query()->where('external_reference', $payload['external_reference'])->sole();
    expect($results['first'])->toBe($conversion->id)
        ->and($results['second'])->toBe($conversion->id)
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->id)->where('currency', 'USD')->sole()->holding_minor)->toBe(1000);
});
