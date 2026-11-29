<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\CommissionType;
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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    // Settings cache outlives RefreshDatabase rollbacks within a process.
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
    describe('calculateBonuses', function (): void {
        // calculateBonuses uses HAVING clauses that are not compatible with the
        // SQLite test connection. These tests verify the method signature only.

        test('method signature accepts nullable Carbon parameters', function (): void {
            $reflection = new ReflectionMethod(PerformanceBonusQueries::class, 'calculateBonuses');
            $params = $reflection->getParameters();

            expect($params)->toHaveCount(2);
            expect($params[0]->getName())->toBe('from');
            expect($params[0]->allowsNull())->toBeTrue();
            expect($params[1]->getName())->toBe('to');
            expect($params[1]->allowsNull())->toBeTrue();
        });

        test('method returns array', function (): void {
            $reflection = new ReflectionMethod(PerformanceBonusQueries::class, 'calculateBonuses');
            $returnType = $reflection->getReturnType();

            expect($returnType)->not->toBeNull();
            expect($returnType->getName())->toBe('array');
        });
    });

    describe('awardBonuses', function (): void {
        test('returns count of awarded bonuses', function (): void {
            $bonuses = [
                [
                    'affiliate_id' => $this->affiliate->id,
                    'affiliate_name' => $this->affiliate->name,
                    'bonus_type' => 'top_performer',
                    'amount_minor' => 5000,
                    'reason' => 'Test bonus',
                    'metrics' => ['test' => true],
                ],
            ];

            $result = app(PerformanceBonusPosting::class)->award($bonuses);

            expect($result)->toBe(1);
        });

        test('does not award the same bonus period twice', function (): void {
            $bonuses = [
                [
                    'affiliate_id' => $this->affiliate->id,
                    'affiliate_name' => $this->affiliate->name,
                    'bonus_type' => 'top_performer',
                    'amount_minor' => 5000,
                    'reason' => 'Test bonus',
                    'metrics' => ['period' => '2026-07'],
                ],
            ];

            expect(app(PerformanceBonusPosting::class)->award($bonuses))->toBe(1)
                ->and(app(PerformanceBonusPosting::class)->award($bonuses))->toBe(0)
                ->and(AffiliateConversion::where('affiliate_id', $this->affiliate->id)->count())->toBe(1);
        });

        test('increments affiliate balance available amount', function (): void {
            AffiliateBalance::create([
                'affiliate_id' => $this->affiliate->id,
                'currency' => 'USD',
                'holding_minor' => 0,
                'available_minor' => 1000,
                'lifetime_earnings_minor' => 1000,
                'minimum_payout_minor' => 5000,
            ]);

            $bonuses = [
                [
                    'affiliate_id' => $this->affiliate->id,
                    'affiliate_name' => $this->affiliate->name,
                    'bonus_type' => 'test',
                    'amount_minor' => 2500,
                    'reason' => 'Test bonus',
                    'metrics' => [],
                ],
            ];

            app(PerformanceBonusPosting::class)->award($bonuses);

            $balance = AffiliateBalance::where('affiliate_id', $this->affiliate->id)->first();
            expect($balance->available_minor)->toBe(3500); // 1000 + 2500
        });

        test('increments lifetime_earnings_minor', function (): void {
            AffiliateBalance::create([
                'affiliate_id' => $this->affiliate->id,
                'currency' => 'USD',
                'holding_minor' => 0,
                'available_minor' => 0,
                'lifetime_earnings_minor' => 5000,
                'minimum_payout_minor' => 5000,
            ]);

            $bonuses = [
                [
                    'affiliate_id' => $this->affiliate->id,
                    'affiliate_name' => $this->affiliate->name,
                    'bonus_type' => 'test',
                    'amount_minor' => 1000,
                    'reason' => 'Test bonus',
                    'metrics' => [],
                ],
            ];

            app(PerformanceBonusPosting::class)->award($bonuses);

            $balance = AffiliateBalance::where('affiliate_id', $this->affiliate->id)->first();
            expect($balance->lifetime_earnings_minor)->toBe(6000);
        });

        test('creates bonus conversion record', function (): void {
            AffiliateBalance::create([
                'affiliate_id' => $this->affiliate->id,
                'currency' => 'USD',
                'holding_minor' => 0,
                'available_minor' => 0,
                'lifetime_earnings_minor' => 0,
                'minimum_payout_minor' => 5000,
            ]);

            $bonuses = [
                [
                    'affiliate_id' => $this->affiliate->id,
                    'affiliate_name' => $this->affiliate->name,
                    'bonus_type' => 'top_performer',
                    'amount_minor' => 5000,
                    'reason' => 'Performance bonus',
                    'metrics' => ['position' => 1],
                ],
            ];

            app(PerformanceBonusPosting::class)->award($bonuses);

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
                    'reason' => 'Test bonus',
                    'metrics' => [],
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
                    'reason' => 'Test bonus',
                    'metrics' => [],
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
                    'reason' => 'Test bonus',
                    'metrics' => [],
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
        test('returns an array', function (): void {
            $result = $this->service->getLeaderboard();

            expect($result)->toBeArray();
        });

        test('returns an empty array when no conversions', function (): void {
            $result = $this->service->getLeaderboard();

            expect($result)->toBeEmpty();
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

            // First affiliate - lower revenue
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

            // Second affiliate - higher revenue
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
            // Conversion in range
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

            // Conversion out of range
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
            expect($result[0]['total_revenue'])->toBe(8000); // Only in-range conversion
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
