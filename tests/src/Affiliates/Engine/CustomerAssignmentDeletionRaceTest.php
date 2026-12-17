<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentRemovalGuard;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateRemoval;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\EngineRace;

function customerAssignmentRaceAffiliate(string $code): Affiliate
{
    return Affiliate::query()->create([
        'code' => $code,
        'name' => 'Customer Assignment Race Affiliate',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

test('customer assignment creation and affiliate deletion serialize on the affiliate row', function (bool $assignFirst): void {
    $this->useEngine();

    $affiliate = customerAssignmentRaceAffiliate('CUST-RACE-' . Str::upper(Str::random(8)));
    $affiliateId = (string) $affiliate->getKey();
    $customerId = 'cust-race-' . Str::lower(Str::random(10));
    $consent = ['given_at' => CarbonImmutable::now()->subDay()->toIso8601String(), 'source' => 'checkout'];

    $assign = fn (): array => ['assigned' => app(CustomerAssignmentAdministration::class)->assign($affiliateId, null, 'user', $customerId, ['consent' => $consent])];
    $attemptAssign = function () use ($assign): array {
        try {
            return $assign();
        } catch (InvalidArgumentException) {
            return ['assigned' => null];
        }
    };
    $delete = fn (): array => ['deleted' => app(AffiliateRemoval::class)->delete($affiliateId)];
    $attemptDelete = function () use ($delete): array {
        try {
            return $delete();
        } catch (ValidationException) {
            return ['deleted' => false];
        }
    };

    $first = $assignFirst ? $assign : $delete;
    $second = $assignFirst ? $attemptDelete : $attemptAssign;

    $results = EngineRace::run([
        'first' => function (string $workdir) use ($first, $affiliateId): array {
            return DB::transaction(function () use ($workdir, $first, $affiliateId): array {
                Affiliate::query()->lockForUpdate()->findOrFail($affiliateId);
                file_put_contents($workdir . '/affiliate-locked', '1');
                EngineRace::awaitBlockedPeer($workdir . '/contender.pid');

                return $first();
            });
        },
        'second' => function (string $workdir) use ($second): array {
            EngineRace::awaitMarker($workdir . '/affiliate-locked');
            EngineRace::publishDatabasePid($workdir . '/contender.pid');

            return $second();
        },
    ]);

    if ($assignFirst) {
        $assignment = AffiliateCustomerAssignment::query()->where('affiliate_id', $affiliateId)->sole();

        expect($results['first']['assigned'])->toBe((string) $assignment->getKey())
            ->and($results['second'])->toBe(['deleted' => false])
            ->and(Affiliate::query()->whereKey($affiliateId)->exists())->toBeTrue()
            ->and($assignment->status)->toBe('active')
            ->and(app(CustomerAssignmentReader::class)->activeFor('user', $customerId, null)?->id)->toBe((string) $assignment->getKey());
    } else {
        expect($results['first'])->toBe(['deleted' => true])
            ->and($results['second'])->toBe(['assigned' => null])
            ->and(Affiliate::query()->whereKey($affiliateId)->exists())->toBeFalse()
            ->and(AffiliateCustomerAssignment::query()->where('affiliate_id', $affiliateId)->count())->toBe(0);
    }
})->with([
    'assign first' => true,
    'delete first' => false,
]);

test('live customer assignment predicate requires the affiliate lock transaction', function (): void {
    $this->useEngine();

    $affiliate = customerAssignmentRaceAffiliate('CUST-PRED-' . Str::upper(Str::random(8)));
    $affiliateId = (string) $affiliate->getKey();
    $consent = ['given_at' => CarbonImmutable::now()->subDay()->toIso8601String(), 'source' => 'checkout'];
    $assignmentId = app(CustomerAssignmentAdministration::class)->assign($affiliateId, null, 'user', 'cust-pred-engine', ['consent' => $consent]);
    $guard = app(CustomerAssignmentRemovalGuard::class);
    $identity = spl_object_id((new AffiliateCustomerAssignment)->getConnection());

    expect(fn () => $guard->hasLiveAssignments($affiliateId, $identity))->toThrow(LogicException::class);

    $inside = DB::transaction(function () use ($affiliateId, $guard, $identity): array {
        Affiliate::query()->lockForUpdate()->findOrFail($affiliateId);
        $live = $guard->hasLiveAssignments($affiliateId, $identity);

        try {
            $guard->assertCanRemove($affiliateId, $identity);
            $blocked = false;
        } catch (ValidationException) {
            $blocked = true;
        }

        try {
            $guard->hasLiveAssignments($affiliateId, -1);
            $mismatch = false;
        } catch (LogicException) {
            $mismatch = true;
        }

        return [$live, $blocked, $mismatch];
    });

    expect($inside)->toBe([true, true, true]);

    app(CustomerAssignmentAdministration::class)->terminate($assignmentId, 'done');

    expect(DB::transaction(function () use ($affiliateId, $guard, $identity): bool {
        Affiliate::query()->lockForUpdate()->findOrFail($affiliateId);

        return $guard->hasLiveAssignments($affiliateId, $identity);
    }))->toBeFalse();
});

test('customer assignment renewal and affiliate deletion serialize on the affiliate row', function (bool $renewFirst): void {
    $this->useEngine();

    $affiliate = customerAssignmentRaceAffiliate('CUST-RENEW-RACE-' . Str::upper(Str::random(8)));
    $affiliateId = (string) $affiliate->getKey();
    $customerId = 'cust-renew-race-' . Str::lower(Str::random(10));
    $consent = ['given_at' => CarbonImmutable::now()->subDays(3)->toIso8601String(), 'source' => 'checkout'];
    $expiresAt = CarbonImmutable::now()->subDay();
    $assignmentId = app(CustomerAssignmentAdministration::class)->assign($affiliateId, null, 'user', $customerId, [
        'consent' => $consent,
        'expires_at' => $expiresAt,
    ]);

    $renew = function () use ($assignmentId): array {
        app(CustomerAssignmentAdministration::class)->renew($assignmentId, CarbonImmutable::now()->addDays(30));

        return ['renewed' => true];
    };
    $attemptRenew = function () use ($renew): array {
        try {
            return $renew();
        } catch (LogicException) {
            return ['renewed' => false];
        }
    };
    $delete = fn (): array => ['deleted' => app(AffiliateRemoval::class)->delete($affiliateId)];
    $attemptDelete = function () use ($delete): array {
        try {
            return $delete();
        } catch (ValidationException) {
            return ['deleted' => false];
        }
    };

    $first = $renewFirst ? $renew : $delete;
    $second = $renewFirst ? $attemptDelete : $attemptRenew;

    $results = EngineRace::run([
        'first' => function (string $workdir) use ($first, $affiliateId): array {
            return DB::transaction(function () use ($workdir, $first, $affiliateId): array {
                Affiliate::query()->lockForUpdate()->findOrFail($affiliateId);
                file_put_contents($workdir . '/affiliate-locked', '1');
                EngineRace::awaitBlockedPeer($workdir . '/contender.pid');

                return $first();
            });
        },
        'second' => function (string $workdir) use ($second): array {
            EngineRace::awaitMarker($workdir . '/affiliate-locked');
            EngineRace::publishDatabasePid($workdir . '/contender.pid');

            return $second();
        },
    ]);

    $assignment = AffiliateCustomerAssignment::query()->whereKey($assignmentId)->sole();

    if ($renewFirst) {
        expect($results['first'])->toBe(['renewed' => true])
            ->and($results['second'])->toBe(['deleted' => false])
            ->and(Affiliate::query()->whereKey($affiliateId)->exists())->toBeTrue()
            ->and($assignment->expires_at?->greaterThan(CarbonImmutable::now()))->toBeTrue()
            ->and(app(CustomerAssignmentReader::class)->activeFor('user', $customerId, null)?->id)->toBe($assignmentId);
    } else {
        expect($results['first'])->toBe(['deleted' => true])
            ->and($results['second'])->toBe(['renewed' => false])
            ->and(Affiliate::query()->whereKey($affiliateId)->exists())->toBeFalse()
            ->and($assignment->status)->toBe('active')
            ->and($assignment->expires_at?->toIso8601String())->toBe($expiresAt->toIso8601String())
            ->and(app(CustomerAssignmentReader::class)->activeFor('user', $customerId, null))->toBeNull();
    }
})->with([
    'renew first' => true,
    'delete first' => false,
]);

test('customer reassignment and target affiliate deletion serialize on the target affiliate row', function (bool $reassignFirst): void {
    $this->useEngine();

    $oldAffiliate = customerAssignmentRaceAffiliate('CUST-REASSIGN-OLD-' . Str::upper(Str::random(8)));
    $targetAffiliate = customerAssignmentRaceAffiliate('CUST-REASSIGN-NEW-' . Str::upper(Str::random(8)));
    $oldAffiliateId = (string) $oldAffiliate->getKey();
    $targetAffiliateId = (string) $targetAffiliate->getKey();
    $customerId = 'cust-reassign-race-' . Str::lower(Str::random(10));
    $consent = ['given_at' => CarbonImmutable::now()->subDay()->toIso8601String(), 'source' => 'checkout'];
    $assignmentId = app(CustomerAssignmentAdministration::class)->assign($oldAffiliateId, null, 'user', $customerId, ['consent' => $consent]);

    $reassign = fn (): array => ['assigned' => app(CustomerAssignmentAdministration::class)->reassign('user', $customerId, null, $targetAffiliateId, ['consent' => $consent])];
    $attemptReassign = function () use ($reassign): array {
        try {
            return $reassign();
        } catch (InvalidArgumentException) {
            return ['assigned' => null];
        }
    };
    $delete = fn (): array => ['deleted' => app(AffiliateRemoval::class)->delete($targetAffiliateId)];
    $attemptDelete = function () use ($delete): array {
        try {
            return $delete();
        } catch (ValidationException) {
            return ['deleted' => false];
        }
    };

    $first = $reassignFirst ? $reassign : $delete;
    $second = $reassignFirst ? $attemptDelete : $attemptReassign;

    $results = EngineRace::run([
        'first' => function (string $workdir) use ($first, $targetAffiliateId): array {
            return DB::transaction(function () use ($workdir, $first, $targetAffiliateId): array {
                Affiliate::query()->lockForUpdate()->findOrFail($targetAffiliateId);
                file_put_contents($workdir . '/affiliate-locked', '1');
                EngineRace::awaitBlockedPeer($workdir . '/contender.pid');

                return $first();
            });
        },
        'second' => function (string $workdir) use ($second): array {
            EngineRace::awaitMarker($workdir . '/affiliate-locked');
            EngineRace::publishDatabasePid($workdir . '/contender.pid');

            return $second();
        },
    ]);

    if ($reassignFirst) {
        $newAssignment = AffiliateCustomerAssignment::query()->where('affiliate_id', $targetAffiliateId)->sole();

        expect($results['first']['assigned'])->toBe((string) $newAssignment->getKey())
            ->and($results['second'])->toBe(['deleted' => false])
            ->and(Affiliate::query()->whereKey($targetAffiliateId)->exists())->toBeTrue()
            ->and(AffiliateCustomerAssignment::query()->findOrFail($assignmentId)->status)->toBe('terminated')
            ->and(app(CustomerAssignmentReader::class)->activeFor('user', $customerId, null)?->id)->toBe((string) $newAssignment->getKey());
    } else {
        expect($results['first'])->toBe(['deleted' => true])
            ->and($results['second'])->toBe(['assigned' => null])
            ->and(Affiliate::query()->whereKey($targetAffiliateId)->exists())->toBeFalse()
            ->and(AffiliateCustomerAssignment::query()->where('affiliate_id', $targetAffiliateId)->count())->toBe(0)
            ->and(AffiliateCustomerAssignment::query()->findOrFail($assignmentId)->status)->toBe('active')
            ->and(app(CustomerAssignmentReader::class)->activeFor('user', $customerId, null)?->id)->toBe($assignmentId);
    }
})->with([
    'reassign first' => true,
    'delete first' => false,
]);

test('historical customer assignment consumption cannot revive against affiliate deletion', function (): void {
    $this->useEngine();

    $affiliate = customerAssignmentRaceAffiliate('CUST-CONSUME-RACE-' . Str::upper(Str::random(8)));
    $affiliateId = (string) $affiliate->getKey();
    $customerId = 'cust-consume-race-' . Str::lower(Str::random(10));
    $consent = ['given_at' => CarbonImmutable::now()->subDays(3)->toIso8601String(), 'source' => 'checkout'];
    $expiresAt = CarbonImmutable::now()->subDay();
    $assignmentId = app(CustomerAssignmentAdministration::class)->assign($affiliateId, null, 'user', $customerId, [
        'consent' => $consent,
        'conversion_limit' => 1,
        'expires_at' => $expiresAt,
    ]);
    AffiliateCustomerAssignment::query()->whereKey($assignmentId)->update(['assigned_at' => CarbonImmutable::now()->subDays(2)]);
    $historicalAt = CarbonImmutable::now()->subHours(36);

    $consume = fn (): array => ['consumed' => app(CustomerAssignmentReader::class)->consume($assignmentId, $historicalAt)];
    $delete = fn (): array => ['deleted' => app(AffiliateRemoval::class)->delete($affiliateId)];

    $results = EngineRace::run([
        'first' => function (string $workdir) use ($delete, $affiliateId): array {
            return DB::transaction(function () use ($workdir, $delete, $affiliateId): array {
                Affiliate::query()->lockForUpdate()->findOrFail($affiliateId);
                file_put_contents($workdir . '/affiliate-locked', '1');
                EngineRace::awaitMarker($workdir . '/consume-done');

                return $delete();
            });
        },
        'second' => function (string $workdir) use ($consume): array {
            EngineRace::awaitMarker($workdir . '/affiliate-locked');
            $result = $consume();
            file_put_contents($workdir . '/consume-done', '1');

            return $result;
        },
    ]);

    $assignment = AffiliateCustomerAssignment::query()->whereKey($assignmentId)->sole();

    expect($results['second'])->toBe(['consumed' => true])
        ->and($results['first'])->toBe(['deleted' => true])
        ->and(Affiliate::query()->whereKey($affiliateId)->exists())->toBeFalse()
        ->and($assignment->conversions_used)->toBe(1)
        ->and($assignment->status)->toBe('expired')
        ->and($assignment->expires_at?->toIso8601String())->toBe($expiresAt->toIso8601String())
        ->and(app(CustomerAssignmentReader::class)->activeFor('user', $customerId, null))->toBeNull();
    expect(app(CustomerAssignmentReader::class)->consume($assignmentId, $historicalAt))->toBeFalse()
        ->and(AffiliateCustomerAssignment::query()->findOrFail($assignmentId)->conversions_used)->toBe(1);
});
