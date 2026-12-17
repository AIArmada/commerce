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

    expect(DB::transaction(fn (): bool => $guard->hasLiveAssignments($affiliateId, $identity)))->toBeFalse();
});
