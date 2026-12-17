<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusPosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EngineRace;

function performanceBonusOwnerRaceConfigure(): void
{
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => true,
        'affiliates.owner.auto_assign_on_create' => true,
        'affiliates.accounting.single_payer_reference' => 'test-payer',
        'affiliates.bonuses.top_performer' => [
            'enabled' => true,
            'positions' => [1 => 5000, 2 => 0, 3 => 1000],
            'min_revenue' => 0,
            'min_revenue_currency' => 'USD',
        ],
    ]);
}

function performanceBonusOwnerRaceScope(?User $owner): string
{
    return hash('sha256', json_encode([$owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey()], JSON_THROW_ON_ERROR));
}

function performanceBonusOwnerRacePrefix(?User $owner, string $period): string
{
    $scope = performanceBonusOwnerRaceScope($owner);

    return "performance-bonus:rank:{$scope}:{$period}:";
}

function performanceBonusOwnerRaceUser(string $label): User
{
    return User::query()->create([
        'name' => 'Ranked Bonus Owner ' . $label,
        'email' => 'ranked-bonus-owner-' . Str::lower($label) . '-' . Str::lower(Str::random(8)) . '@example.com',
        'password' => 'secret',
    ]);
}

/**
 * @return array{batch: list<array<string, mixed>>, period: string, affiliates: list<Affiliate>}
 */
function performanceBonusOwnerRaceSeed(User $owner, string $label): array
{
    performanceBonusOwnerRaceConfigure();

    return OwnerContext::withOwner($owner, function () use ($label): array {
        $from = CarbonImmutable::now()->startOfMonth()->subMonth();
        $affiliates = [];

        foreach ([30000, 20000, 10000] as $index => $revenue) {
            $affiliate = Affiliate::create([
                'code' => 'BONUS-OWNER-' . $label . '-' . ($index + 1) . '-' . Str::upper(Str::random(8)),
                'name' => 'Ranked Bonus Owner ' . $label . ' Affiliate ' . ($index + 1),
                'status' => Active::class,
                'commission_type' => CommissionType::Percentage,
                'commission_rate' => 1000,
                'currency' => 'USD',
            ]);

            AffiliateConversion::create([
                'affiliate_id' => $affiliate->id,
                'affiliate_code' => $affiliate->code,
                'order_reference' => 'BONUS-OWNER-SEED-' . $label . '-' . $index . '-' . Str::lower(Str::random(8)),
                'commission_currency' => 'USD',
                'value_minor' => $revenue,
                'commission_minor' => 0,
                'status' => ApprovedConversion::class,
                'occurred_at' => $from->addDay(),
            ]);

            AffiliateBalance::create([
                'affiliate_id' => $affiliate->id,
                'payer_reference' => 'test-payer',
                'currency' => 'USD',
                'holding_minor' => 0,
                'available_minor' => 0,
                'lifetime_earnings_minor' => 0,
                'minimum_payout_minor' => 5000,
            ]);

            $affiliates[] = $affiliate;
        }

        return [
            'batch' => app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses('top_performer', $from, $from->endOfMonth()),
            'period' => $from->format('Y-m'),
            'affiliates' => $affiliates,
        ];
    });
}

/**
 * @param  list<array<string, mixed>>  $batch
 * @return array{awarded: int}
 */
function performanceBonusOwnerRaceAward(?User $owner, array $batch): array
{
    performanceBonusOwnerRaceConfigure();

    return OwnerContext::withOwner($owner, fn (): array => [
        'awarded' => app(PerformanceBonusPosting::class)->award($batch),
    ]);
}

/**
 * @param  list<array<string, mixed>>  $batch
 * @param  list<Affiliate>  $affiliates
 */
function performanceBonusOwnerRaceAssertPosted(User $owner, array $batch, string $period, array $affiliates): void
{
    OwnerContext::withOwner($owner, function () use ($owner, $batch, $period, $affiliates): void {
        $scope = performanceBonusOwnerRaceScope($owner);
        $prefix = performanceBonusOwnerRacePrefix($owner, $period);
        $expectedAwards = [];

        foreach ($batch as $bonus) {
            $expectedAwards[] = [
                'position' => $bonus['metrics']['position'],
                'affiliate_id' => $bonus['affiliate_id'],
                'currency' => $bonus['currency'],
                'amount_minor' => $bonus['amount_minor'],
                'metrics' => $bonus['metrics'],
            ];
        }

        $conversions = AffiliateConversion::query()
            ->whereNotNull('performance_bonus_key')
            ->orderBy('performance_bonus_key')
            ->get();

        expect($conversions)->toHaveCount(2);

        foreach ($batch as $index => $bonus) {
            $conversion = $conversions[$index];
            $key = $prefix . $bonus['metrics']['position'];

            expect($conversion->affiliate_id)->toBe($bonus['affiliate_id'])
                ->and($conversion->owner_type)->toBe($owner->getMorphClass())
                ->and((string) $conversion->owner_id)->toBe((string) $owner->getKey())
                ->and($conversion->performance_bonus_key)->toBe($key)
                ->and($conversion->commission_minor)->toBe($bonus['amount_minor'])
                ->and($conversion->commission_currency)->toBe('USD')
                ->and($conversion->status->equals(ApprovedConversion::class))->toBeTrue()
                ->and($conversion->metadata['ranking_outcome'])->toEqual([
                    'scope' => $scope,
                    'period' => $period,
                    'awards' => $expectedAwards,
                ]);
        }

        $expectedBalances = [
            (string) $affiliates[0]->id => 5000,
            (string) $affiliates[1]->id => 0,
            (string) $affiliates[2]->id => 1000,
        ];

        foreach ($expectedBalances as $affiliateId => $expectedMinor) {
            $balance = AffiliateBalance::query()
                ->where('affiliate_id', $affiliateId)
                ->where('payer_reference', 'test-payer')
                ->where('currency', 'USD')
                ->sole();

            expect($balance->available_minor)->toBe($expectedMinor)
                ->and($balance->lifetime_earnings_minor)->toBe($expectedMinor)
                ->and($balance->holding_minor)->toBe(0);
        }
    });
}

/**
 * @param  list<string>  $affiliateIds
 */
function performanceBonusOwnerRaceAssertNoBonusWrites(array $affiliateIds): void
{
    expect(DB::table((new AffiliateConversion)->getTable())->whereNotNull('performance_bonus_key')->count())->toBe(0)
        ->and(DB::table((new AffiliateBalance)->getTable())->whereIn('affiliate_id', $affiliateIds)->where('available_minor', '<>', 0)->count())->toBe(0)
        ->and(DB::table((new AffiliateBalance)->getTable())->whereIn('affiliate_id', $affiliateIds)->where('lifetime_earnings_minor', '<>', 0)->count())->toBe(0);
}

test('concurrent writers for different owners post the same ranked period independently', function (): void {
    $this->useEngine();

    $ownerA = performanceBonusOwnerRaceUser('A');
    $ownerB = performanceBonusOwnerRaceUser('B');
    ['batch' => $batchA, 'period' => $period, 'affiliates' => $affiliatesA] = performanceBonusOwnerRaceSeed($ownerA, 'A');
    ['batch' => $batchB, 'affiliates' => $affiliatesB] = performanceBonusOwnerRaceSeed($ownerB, 'B');

    expect(array_column($batchA, 'amount_minor'))->toBe([5000, 1000])
        ->and(array_column($batchB, 'amount_minor'))->toBe([5000, 1000])
        ->and(array_column(array_column($batchA, 'metrics'), 'position'))->toBe([1, 3])
        ->and(array_column(array_column($batchB, 'metrics'), 'position'))->toBe([1, 3])
        ->and(array_intersect(array_column($batchA, 'affiliate_id'), array_column($batchB, 'affiliate_id')))->toBe([])
        ->and(DB::table((new AffiliateConversion)->getTable())->whereNotNull('performance_bonus_key')->count())->toBe(0);

    $prefixA = performanceBonusOwnerRacePrefix($ownerA, $period);

    $results = EngineRace::run([
        'first' => function (string $workdir) use ($ownerA, $batchA, $prefixA): array {
            return DB::transaction(function () use ($ownerA, $batchA, $prefixA, $workdir): array {
                DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$prefixA]);
                file_put_contents($workdir . '/bonus-owner-a-locked', '1');
                EngineRace::awaitMarker($workdir . '/bonus-owner-b-done');

                return performanceBonusOwnerRaceAward($ownerA, $batchA);
            });
        },
        'second' => function (string $workdir) use ($ownerB, $batchB): array {
            EngineRace::awaitMarker($workdir . '/bonus-owner-a-locked');
            EngineRace::publishDatabasePid($workdir . '/contender.pid');
            $result = performanceBonusOwnerRaceAward($ownerB, $batchB);
            file_put_contents($workdir . '/bonus-owner-b-done', '1');

            return $result;
        },
    ]);

    expect($results['first'])->toBe(['awarded' => 2])
        ->and($results['second'])->toBe(['awarded' => 2])
        ->and(DB::table((new AffiliateConversion)->getTable())->count())->toBe(10)
        ->and(DB::table((new AffiliateConversion)->getTable())->whereNotNull('performance_bonus_key')->count())->toBe(4)
        ->and(DB::table((new AffiliateBalance)->getTable())->count())->toBe(6);

    performanceBonusOwnerRaceAssertPosted($ownerA, $batchA, $period, $affiliatesA);
    performanceBonusOwnerRaceAssertPosted($ownerB, $batchB, $period, $affiliatesB);

    expect(performanceBonusOwnerRaceAward($ownerA, $batchA))->toBe(['awarded' => 0])
        ->and(performanceBonusOwnerRaceAward($ownerB, $batchB))->toBe(['awarded' => 0]);

    performanceBonusOwnerRaceAssertPosted($ownerA, $batchA, $period, $affiliatesA);
    performanceBonusOwnerRaceAssertPosted($ownerB, $batchB, $period, $affiliatesB);
});

test('cross-owner global and mixed ranked submissions reject without writes', function (): void {
    $this->useEngine();

    $ownerA = performanceBonusOwnerRaceUser('A');
    $ownerB = performanceBonusOwnerRaceUser('B');
    ['batch' => $batchA, 'period' => $period, 'affiliates' => $affiliatesA] = performanceBonusOwnerRaceSeed($ownerA, 'A');
    ['batch' => $batchB, 'affiliates' => $affiliatesB] = performanceBonusOwnerRaceSeed($ownerB, 'B');

    $affiliateIds = [...array_map(static fn (Affiliate $affiliate): string => (string) $affiliate->id, $affiliatesA), ...array_map(static fn (Affiliate $affiliate): string => (string) $affiliate->id, $affiliatesB)];
    $mixed = [$batchA[0], $batchB[1]];

    expect(array_column(array_column($batchA, 'metrics'), 'position'))->toBe([1, 3])
        ->and(array_column(array_column($batchB, 'metrics'), 'position'))->toBe([1, 3]);

    performanceBonusOwnerRaceAssertNoBonusWrites($affiliateIds);

    expect(fn (): array => performanceBonusOwnerRaceAward($ownerB, $batchA))->toThrow(FinancialValuationUnavailable::class);

    performanceBonusOwnerRaceAssertNoBonusWrites($affiliateIds);

    expect(fn (): array => performanceBonusOwnerRaceAward(null, $batchA))->toThrow(FinancialValuationUnavailable::class);

    performanceBonusOwnerRaceAssertNoBonusWrites($affiliateIds);

    expect(fn (): array => performanceBonusOwnerRaceAward($ownerA, $mixed))->toThrow(FinancialValuationUnavailable::class);

    performanceBonusOwnerRaceAssertNoBonusWrites($affiliateIds);

    expect(fn (): array => performanceBonusOwnerRaceAward(null, $mixed))->toThrow(FinancialValuationUnavailable::class);

    performanceBonusOwnerRaceAssertNoBonusWrites($affiliateIds);

    expect(performanceBonusOwnerRaceAward($ownerA, $batchA))->toBe(['awarded' => 2])
        ->and(DB::table((new AffiliateConversion)->getTable())->where('owner_id', (string) $ownerB->getKey())->whereNotNull('performance_bonus_key')->count())->toBe(0);

    performanceBonusOwnerRaceAssertPosted($ownerA, $batchA, $period, $affiliatesA);

    expect(performanceBonusOwnerRaceAward($ownerB, $batchB))->toBe(['awarded' => 2]);

    performanceBonusOwnerRaceAssertPosted($ownerB, $batchB, $period, $affiliatesB);
});
