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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EngineRace;

function performanceBonusRaceConfigure(): void
{
    config([
        'affiliates.owner.enabled' => false,
        'affiliates.accounting.single_payer_reference' => 'test-payer',
        'affiliates.bonuses.top_performer' => [
            'enabled' => true,
            'positions' => [1 => 5000, 2 => 0, 3 => 1000],
            'min_revenue' => 0,
            'min_revenue_currency' => 'USD',
        ],
    ]);
}

function performanceBonusRaceAdvisoryPrefix(string $period): string
{
    $scope = hash('sha256', json_encode([null, null], JSON_THROW_ON_ERROR));

    return "performance-bonus:rank:{$scope}:{$period}:";
}

/**
 * @return array{batch: list<array<string, mixed>>, period: string, affiliates: list<Affiliate>}
 */
function performanceBonusRaceSeed(): array
{
    performanceBonusRaceConfigure();

    $from = CarbonImmutable::now()->startOfMonth()->subMonth();
    $affiliates = [];

    foreach ([30000, 20000, 10000] as $index => $revenue) {
        $affiliate = Affiliate::create([
            'code' => 'BONUS-RACE-' . ($index + 1) . '-' . Str::upper(Str::random(8)),
            'name' => 'Ranked Bonus Race Affiliate ' . ($index + 1),
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        AffiliateConversion::create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'order_reference' => 'BONUS-RACE-SEED-' . $index . '-' . Str::lower(Str::random(8)),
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
}

/**
 * @param  list<array<string, mixed>>  $batch
 * @return array{awarded: int}
 */
function performanceBonusRaceAward(array $batch): array
{
    performanceBonusRaceConfigure();

    return ['awarded' => app(PerformanceBonusPosting::class)->award($batch)];
}

/**
 * @param  list<array<string, mixed>>  $batch
 * @param  list<Affiliate>  $affiliates
 */
function performanceBonusRaceAssertPosted(array $batch, string $period, array $affiliates): void
{
    $scope = hash('sha256', json_encode([null, null], JSON_THROW_ON_ERROR));
    $prefix = performanceBonusRaceAdvisoryPrefix($period);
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

    expect($conversions)->toHaveCount(2)
        ->and(AffiliateConversion::query()->count())->toBe(5)
        ->and(AffiliateBalance::query()->count())->toBe(3);

    foreach ($batch as $index => $bonus) {
        $conversion = $conversions[$index];
        $key = $prefix . $bonus['metrics']['position'];

        expect($conversion->affiliate_id)->toBe($bonus['affiliate_id'])
            ->and($conversion->performance_bonus_key)->toBe($key)
            ->and($conversion->commission_minor)->toBe($bonus['amount_minor'])
            ->and($conversion->commission_currency)->toBe('USD')
            ->and($conversion->status->equals(ApprovedConversion::class))->toBeTrue()
            ->and($conversion->external_reference)->toBe('BONUS-' . $period . '-' . mb_strtoupper(mb_substr(md5($key), 0, 8)))
            ->and($conversion->metadata['type'])->toBe('performance_bonus')
            ->and($conversion->metadata['bonus_type'])->toBe('top_performer')
            ->and($conversion->metadata['reason'])->toBe($bonus['reason'])
            ->and($conversion->metadata['metrics'])->toEqual($bonus['metrics'])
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
}

test('concurrent writers posting the complete authoritative ranked batch award exactly once', function (): void {
    $this->useEngine();

    ['batch' => $batch, 'period' => $period, 'affiliates' => $affiliates] = performanceBonusRaceSeed();

    expect(array_column($batch, 'amount_minor'))->toBe([5000, 1000])
        ->and(array_column(array_column($batch, 'metrics'), 'position'))->toBe([1, 3])
        ->and(array_column($batch, 'affiliate_id'))->toBe([(string) $affiliates[0]->id, (string) $affiliates[2]->id])
        ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->count())->toBe(0);

    $prefix = performanceBonusRaceAdvisoryPrefix($period);

    $results = EngineRace::run([
        'first' => function (string $workdir) use ($batch, $prefix): array {
            return DB::transaction(function () use ($batch, $prefix, $workdir): array {
                DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$prefix]);
                file_put_contents($workdir . '/bonus-locked', '1');
                EngineRace::awaitBlockedPeer($workdir . '/contender.pid');

                return performanceBonusRaceAward($batch);
            });
        },
        'second' => function (string $workdir) use ($batch): array {
            EngineRace::awaitMarker($workdir . '/bonus-locked');
            EngineRace::publishDatabasePid($workdir . '/contender.pid');

            return performanceBonusRaceAward($batch);
        },
    ]);

    expect($results['first'])->toBe(['awarded' => 2])
        ->and($results['second'])->toBe(['awarded' => 0]);

    performanceBonusRaceAssertPosted($batch, $period, $affiliates);

    expect(app(PerformanceBonusPosting::class)->award($batch))->toBe(0);

    performanceBonusRaceAssertPosted($batch, $period, $affiliates);
});

test('concurrent truncated ranked submission is rejected without partial freeze while the complete batch posts', function (): void {
    $this->useEngine();

    ['batch' => $batch, 'period' => $period, 'affiliates' => $affiliates] = performanceBonusRaceSeed();

    expect(array_column($batch, 'amount_minor'))->toBe([5000, 1000])
        ->and(array_column(array_column($batch, 'metrics'), 'position'))->toBe([1, 3]);

    $posting = app(PerformanceBonusPosting::class);
    $truncated = [$batch[0]];
    $forged = $batch;
    $forged[1]['amount_minor']++;

    expect(fn (): int => $posting->award($truncated))->toThrow(FinancialValuationUnavailable::class)
        ->and(fn (): int => $posting->award($forged))->toThrow(FinancialValuationUnavailable::class)
        ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->count())->toBe(0);

    $prefix = performanceBonusRaceAdvisoryPrefix($period);

    $results = EngineRace::run([
        'forged' => function (string $workdir) use ($truncated, $prefix): array {
            try {
                DB::transaction(function () use ($truncated, $prefix, $workdir): void {
                    DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$prefix]);
                    file_put_contents($workdir . '/bonus-locked', '1');
                    EngineRace::awaitBlockedPeer($workdir . '/contender.pid');

                    performanceBonusRaceAward($truncated);
                });

                return ['rejected' => false];
            } catch (FinancialValuationUnavailable) {
                return ['rejected' => true];
            }
        },
        'valid' => function (string $workdir) use ($batch): array {
            EngineRace::awaitMarker($workdir . '/bonus-locked');
            EngineRace::publishDatabasePid($workdir . '/contender.pid');

            return performanceBonusRaceAward($batch);
        },
    ]);

    expect($results['forged'])->toBe(['rejected' => true])
        ->and($results['valid'])->toBe(['awarded' => 2]);

    performanceBonusRaceAssertPosted($batch, $period, $affiliates);
});
