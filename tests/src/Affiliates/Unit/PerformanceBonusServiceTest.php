<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusPosting;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusQueries;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Settings\AffiliateBonusSettings;
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\States\Paused;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    Artisan::call('settings:clear-cache');

    $this->service = app(PerformanceBonusQueries::class);

    $this->affiliate = Affiliate::create([
        'code' => 'PERF-' . uniqid(),
        'name' => 'Performance Test Affiliate',
        'contact_email' => 'perf@example.com',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
});

describe('PerformanceBonusQueries', function (): void {
    describe('awardBonuses', function (): void {
        test('does not award the same bonus period twice', function (): void {
            $bonuses = [
                [
                    'affiliate_id' => $this->affiliate->id,
                    'affiliate_name' => $this->affiliate->name,
                    'bonus_type' => 'top_performer',
                    'amount_minor' => 5000,
                    'currency' => 'USD',
                    'reason' => 'Test bonus',
                    'metrics' => ['period' => '2026-07', 'position' => 1, 'observed_from' => CarbonImmutable::parse('2026-07-01')->startOfMonth()->format('Y-m-d\TH:i:s.uP'), 'observed_until' => CarbonImmutable::parse('2026-07-01')->endOfMonth()->format('Y-m-d\TH:i:s.uP')],
                ],
            ];

            $this->mock(PerformanceBonusCalculation::class)->shouldReceive('calculatePerformanceBonuses')->once()->andReturn($bonuses);

            expect(app(PerformanceBonusPosting::class)->award($bonuses))->toBe(1)
                ->and(app(PerformanceBonusPosting::class)->award($bonuses))->toBe(0)
                ->and(AffiliateConversion::where('affiliate_id', $this->affiliate->id)->count())->toBe(1);
        });

        test('credits available and lifetime balances and persists an approved bonus conversion', function (): void {
            $balance = AffiliateBalance::create([
                'affiliate_id' => $this->affiliate->id,
                'currency' => 'USD',
                'holding_minor' => 0,
                'available_minor' => 1000,
                'lifetime_earnings_minor' => 5000,
                'minimum_payout_minor' => 5000,
            ]);

            $bonuses = [
                [
                    'affiliate_id' => $this->affiliate->id,
                    'affiliate_name' => $this->affiliate->name,
                    'bonus_type' => 'top_performer',
                    'amount_minor' => 5000,
                    'currency' => 'USD',
                    'reason' => 'Performance bonus',
                    'metrics' => ['period' => '2026-07', 'position' => 1, 'observed_from' => CarbonImmutable::parse('2026-07-01')->startOfMonth()->format('Y-m-d\TH:i:s.uP'), 'observed_until' => CarbonImmutable::parse('2026-07-01')->endOfMonth()->format('Y-m-d\TH:i:s.uP')],
                ],
            ];

            $this->mock(PerformanceBonusCalculation::class)->shouldReceive('calculatePerformanceBonuses')->once()->andReturn($bonuses);

            expect(app(PerformanceBonusPosting::class)->award($bonuses))->toBe(1);

            $balance->refresh();
            expect($balance->available_minor)->toBe(6000)
                ->and($balance->lifetime_earnings_minor)->toBe(10000);

            $conversion = AffiliateConversion::where('affiliate_id', $this->affiliate->id)
                ->where('commission_minor', 5000)
                ->first();

            expect($conversion)->not->toBeNull();
            expect($conversion->status->equals(ApprovedConversion::class))->toBeTrue();
            expect($conversion->metadata['type'])->toBe('performance_bonus');
            expect($conversion->metadata['bonus_type'])->toBe('top_performer');
        });

        test('skips inactive affiliates', function (): void {
            $this->affiliate->update(['status' => Paused::class]);

            $bonuses = [
                [
                    'affiliate_id' => $this->affiliate->id,
                    'affiliate_name' => $this->affiliate->name,
                    'bonus_type' => 'test',
                    'amount_minor' => 5000,
                    'currency' => 'USD',
                    'reason' => 'Test bonus',
                    'metrics' => ['period' => '2026-07', 'observed_from' => CarbonImmutable::parse('2026-07-01')->startOfMonth()->format('Y-m-d\TH:i:s.uP'), 'observed_until' => CarbonImmutable::parse('2026-07-01')->endOfMonth()->format('Y-m-d\TH:i:s.uP')],
                ],
            ];

            $result = app(PerformanceBonusPosting::class)->award($bonuses);

            expect($result)->toBe(0);
        });

        test('skips non-existent affiliates', function (): void {
            $bonuses = [
                [
                    'affiliate_id' => 'non-existent-id',
                    'affiliate_name' => 'Fake',
                    'bonus_type' => 'test',
                    'amount_minor' => 5000,
                    'currency' => 'USD',
                    'reason' => 'Test bonus',
                    'metrics' => ['period' => '2026-07', 'observed_from' => CarbonImmutable::parse('2026-07-01')->startOfMonth()->format('Y-m-d\TH:i:s.uP'), 'observed_until' => CarbonImmutable::parse('2026-07-01')->endOfMonth()->format('Y-m-d\TH:i:s.uP')],
                ],
            ];

            $result = app(PerformanceBonusPosting::class)->award($bonuses);

            expect($result)->toBe(0);
        });

        test('creates balance if not exists', function (): void {
            $bonuses = [
                [
                    'affiliate_id' => $this->affiliate->id,
                    'affiliate_name' => $this->affiliate->name,
                    'bonus_type' => 'test',
                    'amount_minor' => 5000,
                    'currency' => 'USD',
                    'reason' => 'Test bonus',
                    'metrics' => ['period' => '2026-07', 'observed_from' => CarbonImmutable::parse('2026-07-01')->startOfMonth()->format('Y-m-d\TH:i:s.uP'), 'observed_until' => CarbonImmutable::parse('2026-07-01')->endOfMonth()->format('Y-m-d\TH:i:s.uP')],
                ],
            ];

            expect(AffiliateBalance::where('affiliate_id', $this->affiliate->id)->exists())->toBeFalse();

            app(PerformanceBonusPosting::class)->award($bonuses);

            expect(AffiliateBalance::where('affiliate_id', $this->affiliate->id)->exists())->toBeTrue();
        });

        test('returns zero for empty bonus array', function (): void {
            $result = app(PerformanceBonusPosting::class)->award([]);

            expect($result)->toBe(0);
        });
    });

    describe('getLeaderboard', function (): void {
        test('returns an empty array when no conversions', function (): void {
            $result = $this->service->getLeaderboard();

            expect($result)->toBe([]);
        });

        test('includes affiliates with approved conversions', function (): void {
            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'ORD-001',
                'subtotal_minor' => 5000,
                'total_minor' => 5000,
                'commission_minor' => 500,
                'status' => ApprovedConversion::class,
                'occurred_at' => CarbonImmutable::now(),
            ]);

            $result = $this->service->getLeaderboard();

            expect($result)->toHaveCount(1);
            expect($result[0]['affiliate_id'])->toBe($this->affiliate->id);
        });

        test('excludes pending conversions', function (): void {
            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'ORD-002',
                'subtotal_minor' => 5000,
                'total_minor' => 5000,
                'commission_minor' => 500,
                'status' => PendingConversion::class,
                'occurred_at' => CarbonImmutable::now(),
            ]);

            $result = $this->service->getLeaderboard();

            expect($result)->toBeEmpty();
        });

        test('orders by total_revenue descending', function (): void {
            $affiliate2 = Affiliate::create([
                'code' => 'LEAD-' . uniqid(),
                'name' => 'Leaderboard Affiliate 2',
                'contact_email' => 'lead2@example.com',
                'status' => Active::class,
                'commission_type' => CommissionType::Percentage,
                'commission_rate' => 1000,
                'currency' => 'USD',
            ]);

            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'ORD-003',
                'subtotal_minor' => 5000,
                'total_minor' => 5000,
                'value_minor' => 7000,
                'commission_minor' => 500,
                'status' => ApprovedConversion::class,
                'occurred_at' => CarbonImmutable::now(),
            ]);

            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $affiliate2->id,
                'affiliate_code' => $affiliate2->code,
                'order_reference' => 'ORD-004',
                'subtotal_minor' => 10000,
                'total_minor' => 10000,
                'value_minor' => 11000,
                'commission_minor' => 1000,
                'status' => ApprovedConversion::class,
                'occurred_at' => CarbonImmutable::now(),
            ]);

            $result = $this->service->getLeaderboard();

            expect($result)->toHaveCount(2);
            expect($result[0]['affiliate_id'])->toBe($affiliate2->id);
            expect($result[0]['rank'])->toBe(1);
        });

        test('respects limit parameter', function (): void {
            for ($i = 0; $i < 5; $i++) {
                $affiliate = Affiliate::create([
                    'code' => 'LIM-' . uniqid(),
                    'name' => "Limit Affiliate {$i}",
                    'contact_email' => "limit{$i}@example.com",
                    'status' => Active::class,
                    'commission_type' => CommissionType::Percentage,
                    'commission_rate' => 1000,
                    'currency' => 'USD',
                ]);

                AffiliateConversion::create([
                    'commission_currency' => 'USD',
                    'affiliate_id' => $affiliate->id,
                    'affiliate_code' => $affiliate->code,
                    'order_reference' => "ORD-LIM-{$i}",
                    'subtotal_minor' => 1000 * ($i + 1),
                    'total_minor' => 1000 * ($i + 1),
                    'commission_minor' => 100 * ($i + 1),
                    'status' => ApprovedConversion::class,
                    'occurred_at' => CarbonImmutable::now(),
                ]);
            }

            $result = $this->service->getLeaderboard(limit: 3);

            expect($result)->toHaveCount(3);
        });

        test('includes correct metrics in response', function (): void {
            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'ORD-005',
                'subtotal_minor' => 8000,
                'total_minor' => 10000,
                'value_minor' => 13000,
                'commission_minor' => 1000,
                'status' => ApprovedConversion::class,
                'occurred_at' => CarbonImmutable::now(),
            ]);

            $result = $this->service->getLeaderboard();
            $entry = $result[0];

            expect($entry)->toHaveKeys([
                'rank',
                'affiliate_id',
                'affiliate_name',
                'affiliate_code',
                'total_revenue',
                'total_conversions',
                'total_commissions',
                'avg_order_value',
            ]);
            expect($entry['total_revenue'])->toBe(13000);
            expect($entry['total_conversions'])->toBe(1);
            expect($entry['total_commissions'])->toBe(1000);
            expect($entry['avg_order_value'])->toBe(13000.0);
        });

        test('leaderboard counts roots and calculates net average order value with adjustments', function (): void {
            $attributes = [
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'status' => ApprovedConversion::class,
                'occurred_at' => CarbonImmutable::now(),
            ];
            $root = AffiliateConversion::create($attributes + [
                'conversion_type' => 'external',
                'value_minor' => 10000,
                'commission_minor' => 1000,
            ]);
            AffiliateConversion::create($attributes + [
                'conversion_type' => 'adjustment',
                'parent_conversion_id' => $root->getKey(),
                'value_minor' => -4000,
                'commission_minor' => -400,
            ]);

            $entry = $this->service->getLeaderboard()[0];

            expect($entry['total_conversions'])->toBe(1)
                ->and($entry['total_revenue'])->toBe(6000)
                ->and($entry['total_commissions'])->toBe(600)
                ->and($entry['avg_order_value'])->toBe(6000.0);
        });

        test('filters by date range', function (): void {
            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'ORD-IN-RANGE',
                'subtotal_minor' => 5000,
                'total_minor' => 5000,
                'value_minor' => 8000,
                'commission_minor' => 500,
                'status' => ApprovedConversion::class,
                'occurred_at' => CarbonImmutable::now(),
            ]);

            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'ORD-OUT-RANGE',
                'subtotal_minor' => 5000,
                'total_minor' => 5000,
                'value_minor' => 12000,
                'commission_minor' => 500,
                'status' => ApprovedConversion::class,
                'occurred_at' => CarbonImmutable::now()->subMonths(2),
            ]);

            $from = CarbonImmutable::now()->startOfMonth();
            $to = CarbonImmutable::now()->endOfMonth();

            $result = $this->service->getLeaderboard($from, $to);

            expect($result)->toHaveCount(1);
            expect($result[0]['total_revenue'])->toBe(8000);
        });

        test('calculates revenue from value_minor', function (): void {
            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'external_reference' => 'ORD-REVENUE-TEST',
                'value_minor' => 7000,
                'commission_minor' => 700,
                'status' => ApprovedConversion::class,
                'occurred_at' => CarbonImmutable::now(),
            ]);

            $result = $this->service->getLeaderboard();
            $entry = $result[0];

            expect($entry['total_revenue'])->toBe(7000)
                ->and($entry['avg_order_value'])->toBe(7000.0);
        });

        test('honors configured growth min_growth_percent threshold', function (): void {
            AffiliateBonusSettings::fake([
                'growthEnabled' => true,
                'growthBonusAmount' => 7500,
                'growthMinGrowthPercent' => 200,
                'growthMinPreviousRevenue' => 1000,
                'growthMinPreviousRevenueCurrency' => 'USD',
            ]);

            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'ORD-GROWTH-PREV',
                'subtotal_minor' => 10000,
                'total_minor' => 10000,
                'value_minor' => 10000,
                'commission_minor' => 1000,
                'status' => ApprovedConversion::class,
                'occurred_at' => CarbonImmutable::now()->subMonth()->startOfMonth()->addDay(),
            ]);

            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'ORD-GROWTH-CURR',
                'subtotal_minor' => 15000,
                'total_minor' => 15000,
                'value_minor' => 15000,
                'commission_minor' => 1500,
                'status' => ApprovedConversion::class,
                'occurred_at' => CarbonImmutable::now()->startOfMonth()->addDay(),
            ]);

            $bonuses = app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses(
                CommissionRuleType::Growth->value,
                CarbonImmutable::now()->startOfMonth()->toImmutable(),
                CarbonImmutable::now()->endOfMonth()->toImmutable(),
            );

            expect($bonuses)->toBeArray()
                ->toHaveCount(0);
        });
    });
});

test('lists distinct awarded bonus types without including ordinary conversions', function (): void {
    foreach (['top_performer', 'recruitment', 'top_performer'] as $index => $type) {
        AffiliateConversion::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'performance_bonus_key' => 'filter-' . $index,
            'commission_minor' => 100,
            'commission_currency' => 'USD',
            'status' => ApprovedConversion::class,
            'metadata' => ['bonus_type' => $type],
        ]);
    }

    AffiliateConversion::create([
        'affiliate_id' => $this->affiliate->id,
        'affiliate_code' => $this->affiliate->code,
        'commission_minor' => 100,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'metadata' => ['bonus_type' => 'growth'],
    ]);

    expect($this->service->awardedTypes())->toBe([
        'recruitment' => CommissionRuleType::Recruitment->label(),
        'top_performer' => CommissionRuleType::TopPerformer->label(),
    ]);
});

it('preserves posted denomination when the affiliate currency changes', function (): void {
    $bonus = [
        'affiliate_id' => $this->affiliate->id,
        'bonus_type' => 'top_performer',
        'amount_minor' => 5000,
        'currency' => 'USD',
        'reason' => 'Accepted denomination',
        'metrics' => ['period' => '2026-07', 'position' => 1, 'observed_from' => CarbonImmutable::parse('2026-07-01')->startOfMonth()->format('Y-m-d\TH:i:s.uP'), 'observed_until' => CarbonImmutable::parse('2026-07-01')->endOfMonth()->format('Y-m-d\TH:i:s.uP')],
    ];
    $this->mock(PerformanceBonusCalculation::class)->shouldReceive('calculatePerformanceBonuses')->once()->andReturn([$bonus]);
    expect(app(PerformanceBonusPosting::class)->award([$bonus]))->toBe(1);

    $this->affiliate->update(['currency' => 'JPY']);

    expect(app(PerformanceBonusPosting::class)->award([$bonus]))->toBe(0)
        ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->sole()->commission_currency)->toBe('USD');
});

it('refuses a new ranked award when the period already has accepted ledger evidence', function (): void {
    $other = Affiliate::create([
        'code' => 'PERF-FROZEN-' . uniqid(),
        'name' => 'Second candidate',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
    $original = AffiliateConversion::create([
        'affiliate_id' => $this->affiliate->id,
        'affiliate_code' => $this->affiliate->code,
        'performance_bonus_key' => 'accepted-ranking-evidence',
        'commission_minor' => 5000,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::parse('2026-07-31'),
        'metadata' => ['type' => 'performance_bonus', 'bonus_type' => 'top_performer', 'metrics' => ['period' => '2026-07', 'position' => 1, 'observed_from' => CarbonImmutable::parse('2026-07-01')->startOfMonth()->format('Y-m-d\TH:i:s.uP'), 'observed_until' => CarbonImmutable::parse('2026-07-01')->endOfMonth()->format('Y-m-d\TH:i:s.uP')]],
    ]);

    expect(app(PerformanceBonusPosting::class)->award([[
        'affiliate_id' => $other->id,
        'bonus_type' => 'top_performer',
        'currency' => 'USD',
        'amount_minor' => 5000,
        'reason' => 'Recalculated winner',
        'metrics' => ['period' => '2026-07', 'position' => 1, 'observed_from' => CarbonImmutable::parse('2026-07-01')->startOfMonth()->format('Y-m-d\TH:i:s.uP'), 'observed_until' => CarbonImmutable::parse('2026-07-01')->endOfMonth()->format('Y-m-d\TH:i:s.uP')],
    ]]))->toBe(0)
        ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->sole()->id)->toBe($original->id);

    expect(fn () => $original->update(['commission_minor' => 6000]))->toThrow(LogicException::class);
    expect(fn () => $original->delete())->toThrow(LogicException::class);
});

it('rolls back the full ranked batch when a recipient becomes ineligible and stores the complete accepted outcome on retry', function (): void {
    $other = Affiliate::create([
        'code' => 'PERF-ATOMIC-' . uniqid(),
        'name' => 'Second candidate',
        'status' => Paused::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'JPY',
    ]);
    $from = CarbonImmutable::parse('2026-07-01')->startOfMonth();
    $to = $from->endOfMonth();
    $metrics = ['period' => '2026-07', 'observed_from' => $from->format('Y-m-d\TH:i:s.uP'), 'observed_until' => $to->format('Y-m-d\TH:i:s.uP')];
    $batch = [
        ['affiliate_id' => $this->affiliate->id, 'bonus_type' => 'top_performer', 'amount_minor' => 5000, 'currency' => 'USD', 'reason' => 'First', 'metrics' => $metrics + ['position' => 1]],
        ['affiliate_id' => $other->id, 'bonus_type' => 'top_performer', 'amount_minor' => 3000, 'currency' => 'JPY', 'reason' => 'Second', 'metrics' => $metrics + ['position' => 2]],
    ];
    $this->mock(PerformanceBonusCalculation::class)->shouldReceive('calculatePerformanceBonuses')->twice()->andReturn($batch);
    $posting = app(PerformanceBonusPosting::class);

    expect(fn (): int => $posting->award($batch))->toThrow(FinancialValuationUnavailable::class)
        ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->count())->toBe(0)
        ->and(AffiliateBalance::query()->count())->toBe(0);

    $other->update(['status' => Active::class]);

    expect($posting->award($batch))->toBe(2)
        ->and($posting->award($batch))->toBe(0);

    $awards = AffiliateConversion::query()->whereNotNull('performance_bonus_key')->get();
    $outcome = $awards->firstOrFail()->metadata['ranking_outcome'];
    expect($outcome['period'])->toBe('2026-07')
        ->and($outcome['awards'])->toHaveCount(2)
        ->and(array_column($outcome['awards'], 'affiliate_id'))->toBe([$this->affiliate->id, $other->id])
        ->and(array_column($outcome['awards'], 'currency'))->toBe(['USD', 'JPY'])
        ->and($awards->last()->metadata['ranking_outcome'])->toEqual($outcome);

    $first = $awards->firstOrFail();
    expect(fn () => $first->update(['metadata' => array_replace($first->metadata, ['ranking_outcome' => []])]))->toThrow(LogicException::class);
});

it('cannot post a stale partial-month preview even after that month closes', function (string $type): void {
    $from = CarbonImmutable::parse('2026-07-01')->startOfMonth();
    $to = $from->endOfMonth();
    $bonus = [
        'affiliate_id' => $this->affiliate->id, 'bonus_type' => $type, 'amount_minor' => 5000, 'currency' => 'USD', 'reason' => 'Provisional',
        'metrics' => ['period' => '2026-07', 'position' => 1, 'observed_from' => $from->format('Y-m-d\TH:i:s.uP'), 'observed_until' => $to->subDay()->format('Y-m-d\TH:i:s.uP')],
    ];

    expect(fn (): int => app(PerformanceBonusPosting::class)->award([$bonus]))->toThrow(FinancialValuationUnavailable::class)
        ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->count())->toBe(0);

    unset($bonus['metrics']['observed_until']);

    expect(fn (): int => app(PerformanceBonusPosting::class)->award([$bonus]))->toThrow(FinancialValuationUnavailable::class)
        ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->count())->toBe(0);

    $bonus['metrics']['observed_until'] = $to->format('Y-m-d\TH:i:s.uP');

    if ($type === 'top_performer') {
        $this->mock(PerformanceBonusCalculation::class)->shouldReceive('calculatePerformanceBonuses')->once()->andReturn([$bonus]);
    }

    $posting = app(PerformanceBonusPosting::class);

    expect($posting->award([$bonus]))->toBe(1)
        ->and($posting->award([$bonus]))->toBe(0);
})->with(['top_performer', 'recruitment', 'consistency', 'growth']);

it('refuses a mixed-currency reporting leaderboard without complete historical evidence', function (): void {
    config(['affiliates.currency.default' => 'USD']);
    (new ExchangeRateSettings(['base' => 'USD', 'rates' => [], 'history' => []]))->save();
    foreach (['USD', 'JPY'] as $currency) {
        AffiliateConversion::create([
            'affiliate_id' => $this->affiliate->id, 'affiliate_code' => $this->affiliate->code,
            'commission_currency' => $currency, 'value_minor' => 1000, 'commission_minor' => 100,
            'status' => ApprovedConversion::class, 'occurred_at' => CarbonImmutable::now()->subDays(60),
        ]);
    }

    expect(fn (): array => $this->service->getLeaderboard(CarbonImmutable::now()->subDays(61), CarbonImmutable::now()->subDays(59)))
        ->toThrow(FinancialValuationUnavailable::class);
});

it('posts and replays tenant bonuses when automatic owner assignment is disabled', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => false,
    ]);
    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner): void {
        $affiliate = new Affiliate([
            'code' => 'PERF-EXACT-' . uniqid(), 'name' => 'Exact Owner',
            'status' => Active::class, 'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000, 'currency' => 'USD',
        ]);
        $affiliate->forceFill(['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey()])->save();
        $from = CarbonImmutable::now()->startOfMonth()->subMonth();
        $bonus = [
            'affiliate_id' => $affiliate->id, 'bonus_type' => 'top_performer', 'amount_minor' => 5000,
            'currency' => 'USD', 'reason' => 'Exact owner', 'metrics' => [
                'period' => $from->format('Y-m'), 'position' => 1,
                'observed_from' => $from->format('Y-m-d\TH:i:s.uP'),
                'observed_until' => $from->endOfMonth()->format('Y-m-d\TH:i:s.uP'),
            ],
        ];

        $this->mock(PerformanceBonusCalculation::class)->shouldReceive('calculatePerformanceBonuses')->once()->andReturn([$bonus]);
        $posting = app(PerformanceBonusPosting::class);
        expect($posting->award([$bonus]))->toBe(1)
            ->and($posting->award([$bonus]))->toBe(0);

        $conversion = AffiliateConversion::query()->whereNotNull('performance_bonus_key')->sole();
        expect($conversion->owner_type)->toBe($owner->getMorphClass())
            ->and((string) $conversion->owner_id)->toBe((string) $owner->getKey())
            ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->id)->sole()->available_minor)->toBe(5000);
    });
});

it('values complete mixed-currency leaderboard revenue and commission in a common minor unit', function (): void {
    config(['affiliates.currency.default' => 'USD']);
    $from = CarbonImmutable::parse('2026-01-01');
    (new ExchangeRateSettings(['base' => 'USD', 'rates' => [], 'history' => ['2026-01-01' => ['JPY' => 100.0]]]))->save();

    foreach (['USD', 'JPY'] as $currency) {
        AffiliateConversion::create([
            'affiliate_id' => $this->affiliate->id, 'affiliate_code' => $this->affiliate->code,
            'order_reference' => 'LEADERBOARD-' . $currency, 'commission_currency' => $currency,
            'value_minor' => 1000, 'commission_minor' => 100, 'status' => ApprovedConversion::class,
            'occurred_at' => $from->addDay(),
        ]);
    }

    $entry = $this->service->getLeaderboard($from, $from->endOfMonth())[0];
    expect($entry['currency'])->toBe('USD')
        ->and($entry['converted'])->toBeTrue()
        ->and($entry['total_revenue'])->toBe(2000)
        ->and($entry['total_commissions'])->toBe(200)
        ->and($entry['avg_order_value'])->toBe(1000.0);
});

it('calculates the previous closed month by default and posts its bonuses idempotently', function (): void {
    AffiliateBonusSettings::fake([
        'topPerformerEnabled' => true, 'topPerformerMinRevenue' => 0,
        'topPerformerMinRevenueCurrency' => 'USD', 'topPerformerPositions' => [1 => 1000],
        'growthEnabled' => false, 'recruitmentEnabled' => false, 'consistencyEnabled' => false,
    ]);
    $from = CarbonImmutable::now()->startOfMonth()->subMonth();
    AffiliateConversion::create([
        'affiliate_id' => $this->affiliate->id, 'affiliate_code' => $this->affiliate->code,
        'order_reference' => 'CLOSED-BONUS', 'commission_currency' => 'USD',
        'value_minor' => 10000, 'commission_minor' => 1000, 'status' => ApprovedConversion::class,
        'occurred_at' => $from->addDay(),
    ]);

    $bonuses = array_values($this->service->calculateBonuses());
    expect($bonuses)->toHaveCount(1)
        ->and($bonuses[0]['metrics']['period'])->toBe($from->format('Y-m'));
    $posting = app(PerformanceBonusPosting::class);
    expect($posting->award($bonuses))->toBe(1)
        ->and($posting->award($bonuses))->toBe(0);
});

it('uses the affiliate default for blank leaderboard currencies without requiring exchange rates', function (string $blank): void {
    config([
        'affiliates.currency.default' => 'USD',
        'commerce-support.currency.default' => 'MYR',
    ]);
    (new ExchangeRateSettings(['base' => 'USD', 'rates' => [], 'history' => []]))->save();
    $from = CarbonImmutable::now()->startOfMonth()->subMonth();

    foreach (['NATIVE', 'BLANK'] as $suffix) {
        $conversion = AffiliateConversion::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'order_reference' => 'DEFAULT-CURRENCY-' . $suffix,
            'commission_currency' => 'USD',
            'value_minor' => 1000,
            'commission_minor' => 100,
            'status' => ApprovedConversion::class,
            'occurred_at' => $from->addDay(),
        ]);

        if ($suffix === 'BLANK') {
            $conversion->getConnection()->table($conversion->getTable())
                ->where('id', $conversion->getKey())
                ->update(['commission_currency' => $blank]);
        }
    }

    $leaderboard = $this->service->getLeaderboard($from, $from->endOfMonth());
    expect($leaderboard)->toHaveCount(1)
        ->and($leaderboard[0]['currency'])->toBe('USD')
        ->and($leaderboard[0]['converted'])->toBeFalse()
        ->and($leaderboard[0]['total_revenue'])->toBe(2000)
        ->and($leaderboard[0]['total_commissions'])->toBe(200)
        ->and($leaderboard[0]['total_conversions'])->toBe(2)
        ->and($leaderboard[0]['avg_order_value'])->toBe(1000.0);
})->with(['', '   ']);

it('requires the complete authoritative ranked batch before freezing a closed month', function (): void {
    AffiliateBonusSettings::fake([
        'topPerformerEnabled' => true, 'topPerformerMinRevenue' => 0,
        'topPerformerMinRevenueCurrency' => 'USD', 'topPerformerPositions' => [1 => 5000, 2 => 0, 3 => 1000],
    ]);
    $from = CarbonImmutable::now()->startOfMonth()->subMonth();
    $affiliates = [$this->affiliate];

    foreach ([2, 3] as $position) {
        $affiliates[] = Affiliate::create([
            'code' => 'PERF-COMPLETE-' . $position, 'name' => 'Candidate ' . $position,
            'status' => Active::class, 'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000, 'currency' => 'USD',
        ]);
    }

    foreach ($affiliates as $index => $affiliate) {
        AffiliateConversion::create([
            'affiliate_id' => $affiliate->id, 'affiliate_code' => $affiliate->code,
            'order_reference' => 'PERF-COMPLETE-' . $index, 'commission_currency' => 'USD',
            'value_minor' => 30000 - $index * 10000, 'commission_minor' => 1000,
            'status' => ApprovedConversion::class, 'occurred_at' => $from->addDay(),
        ]);
    }

    $batch = app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses('top_performer', $from, $from->endOfMonth());
    $posting = app(PerformanceBonusPosting::class);
    expect(array_column(array_column($batch, 'metrics'), 'position'))->toBe([1, 3])
        ->and(fn (): int => $posting->award([$batch[0]]))->toThrow(FinancialValuationUnavailable::class)
        ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->count())->toBe(0);

    $forged = $batch;
    $forged[1]['amount_minor']++;
    expect(fn (): int => $posting->award($forged))->toThrow(FinancialValuationUnavailable::class)
        ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->count())->toBe(0);

    expect($posting->award(array_reverse($batch)))->toBe(2)
        ->and($posting->award($batch))->toBe(0);
    $awards = AffiliateConversion::query()->whereNotNull('performance_bonus_key')->get();
    expect($awards)->toHaveCount(2)
        ->and(array_column($awards->firstOrFail()->metadata['ranking_outcome']['awards'], 'position'))->toBe([1, 3]);
});
