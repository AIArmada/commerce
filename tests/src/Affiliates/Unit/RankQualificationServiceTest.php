<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\RankQualificationReason;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Upline\Api\RankQualificationApi;
use AIArmada\Affiliates\Features\Upline\Api\UplineApi;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateRank;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateRankHistory;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->service = app(RankQualificationApi::class);
    $this->uplineService = app(UplineApi::class);

    $this->affiliate = Affiliate::create([
        'code' => 'RANK-' . uniqid(),
        'name' => 'Rank Test Affiliate',
        'contact_email' => 'rank@example.com',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
});

describe('RankQualificationApi', function (): void {
    describe('evaluate', function (): void {
        test('returns null when no ranks exist', function (): void {
            $result = $this->service->evaluate((string) $this->affiliate->getKey());

            expect($result)->toBeNull();
        });

        test('returns null when affiliate does not qualify', function (): void {
            AffiliateRank::create([
                'name' => 'Gold',
                'slug' => 'gold',
                'level' => 2,
                'min_personal_sales' => 100000,
                'min_team_sales' => 500000,
                'commission_rate_basis_points' => 0,
                'min_active_downlines' => 10,
                'currency' => 'USD',
            ]);

            $result = $this->service->evaluate((string) $this->affiliate->getKey());

            expect($result)->toBeNull();
        });

        test('returns highest qualifying rank', function (): void {
            $bronzeRank = AffiliateRank::create([
                'name' => 'Bronze',
                'slug' => 'bronze',
                'level' => 1,
                'min_personal_sales' => 0,
                'min_team_sales' => 0,
                'commission_rate_basis_points' => 0,
                'min_active_downlines' => 0,
                'currency' => 'USD',
            ]);

            AffiliateRank::create([
                'name' => 'Silver',
                'slug' => 'silver',
                'level' => 2,
                'min_personal_sales' => 100000,
                'min_team_sales' => 500000,
                'commission_rate_basis_points' => 0,
                'min_active_downlines' => 5,
                'currency' => 'USD',
            ]);

            $result = $this->service->evaluate((string) $this->affiliate->getKey());

            expect($result)->not->toBeNull();
            expect($result->id)->toBe($bronzeRank->id);
            expect($result->name)->toBe('Bronze');
        });

        test('evaluates based on personal sales', function (): void {
            $rank = AffiliateRank::create([
                'name' => 'Sales Rank',
                'slug' => 'sales-rank',
                'level' => 1,
                'min_personal_sales' => 5000,
                'min_team_sales' => 0,
                'commission_rate_basis_points' => 0,
                'min_active_downlines' => 0,
                'currency' => 'USD',
            ]);

            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'SALES-001',
                'subtotal_minor' => 6000,
                'total_minor' => 6000,
                'value_minor' => 7500,
                'commission_minor' => 600,
                'status' => ApprovedConversion::class,
                'occurred_at' => now()->subDays(5),
            ]);

            $result = $this->service->evaluate((string) $this->affiliate->getKey());

            expect($result)->not->toBeNull();
            expect($result->id)->toBe($rank->id);
        });
    });

    describe('processRankChange', function (): void {
        test('assigns qualifying rank and records history once', function (): void {
            $rank = AffiliateRank::create([
                'name' => 'Starter',
                'slug' => 'starter',
                'level' => 1,
                'min_personal_sales' => 0,
                'min_team_sales' => 0,
                'commission_rate_basis_points' => 0,
                'min_active_downlines' => 0,
                'currency' => 'USD',
            ]);

            $this->service->processRankChange((string) $this->affiliate->getKey());

            $this->affiliate->refresh();
            expect($this->affiliate->rank_id)->toBe($rank->id);

            $history = AffiliateRankHistory::where('affiliate_id', $this->affiliate->id)->first();
            expect($history)->not->toBeNull();
            expect($history->to_rank_id)->toBe($rank->id);
            expect($history->reason)->toBe(RankQualificationReason::Qualified);

            $historyCountBefore = AffiliateRankHistory::where('affiliate_id', $this->affiliate->id)->count();
            $this->service->processRankChange((string) $this->affiliate->getKey());
            expect(AffiliateRankHistory::where('affiliate_id', $this->affiliate->id)->count())->toBe($historyCountBefore);
        });
    });

    describe('processAllRankUpgrades', function (): void {
        test('processes all affiliates', function (): void {
            $rank = AffiliateRank::create([
                'name' => 'Entry',
                'slug' => 'entry',
                'level' => 1,
                'min_personal_sales' => 0,
                'min_team_sales' => 0,
                'commission_rate_basis_points' => 0,
                'min_active_downlines' => 0,
                'currency' => 'USD',
            ]);

            Affiliate::create([
                'code' => 'ALL-1-' . uniqid(),
                'name' => 'All Test 1',
                'contact_email' => 'all1@example.com',
                'status' => Active::class,
                'commission_type' => CommissionType::Percentage,
                'commission_rate' => 1000,
                'currency' => 'USD',
            ]);

            Affiliate::create([
                'code' => 'ALL-2-' . uniqid(),
                'name' => 'All Test 2',
                'contact_email' => 'all2@example.com',
                'status' => Active::class,
                'commission_type' => CommissionType::Percentage,
                'commission_rate' => 1000,
                'currency' => 'USD',
            ]);

            $count = $this->service->processAllRankUpgrades();

            expect($count)->toBe(3);

            $affiliatesWithRank = Affiliate::whereNotNull('rank_id')
                ->where('rank_id', $rank->id)
                ->count();
            expect($affiliatesWithRank)->toBe(3);
        });
    });

    test('dry run counts changes without writing rank or history', function (): void {
        AffiliateRank::create([
            'name' => 'Dry run', 'slug' => 'dry-run', 'level' => 1,
            'min_personal_sales' => 0, 'min_team_sales' => 0, 'min_active_downlines' => 0,
            'commission_rate_basis_points' => 0, 'currency' => 'USD',
        ]);

        expect($this->service->processAllRankUpgrades(true))->toBe(1)
            ->and($this->affiliate->fresh()->rank_id)->toBeNull()
            ->and(AffiliateRankHistory::where('affiliate_id', $this->affiliate->id)->count())->toBe(0);
    });

    describe('processBatch', function (): void {
        test('processes multiple affiliates', function (): void {
            $rank = AffiliateRank::create([
                'name' => 'Batch Rank',
                'slug' => 'batch-rank',
                'level' => 1,
                'min_personal_sales' => 0,
                'min_team_sales' => 0,
                'commission_rate_basis_points' => 0,
                'min_active_downlines' => 0,
                'currency' => 'USD',
            ]);

            $affiliate2 = Affiliate::create([
                'code' => 'BATCH-' . uniqid(),
                'name' => 'Batch Affiliate',
                'contact_email' => 'batch@example.com',
                'status' => Active::class,
                'commission_type' => CommissionType::Percentage,
                'commission_rate' => 1000,
                'currency' => 'USD',
            ]);

            $this->service->processBatch([(string) $this->affiliate->getKey(), (string) $affiliate2->getKey()]);

            $this->affiliate->refresh();
            $affiliate2->refresh();

            expect($this->affiliate->rank_id)->toBe($rank->id);
            expect($affiliate2->rank_id)->toBe($rank->id);

            $historyCount = AffiliateRankHistory::whereIn('affiliate_id', [
                $this->affiliate->id,
                $affiliate2->id,
            ])->count();
            expect($historyCount)->toBe(2);
        });
    });

    describe('assignRank', function (): void {
        test('rejects malformed rank identifiers before querying', function (): void {
            expect(fn () => $this->service->assignRank((string) $this->affiliate->getKey(), 'invalid-rank'))
                ->toThrow(InvalidArgumentException::class)
                ->and($this->affiliate->fresh()->rank_id)->toBeNull()
                ->and(AffiliateRankHistory::query()->count())->toBe(0);
        });

        test('manually assigns rank', function (): void {
            $rank = AffiliateRank::create([
                'name' => 'Manual Rank',
                'slug' => 'manual-rank',
                'level' => 5,
                'min_personal_sales' => 1000000,
                'min_team_sales' => 1000000,
                'commission_rate_basis_points' => 0,
                'min_active_downlines' => 100,
                'currency' => 'USD',
            ]);

            $this->service->assignRank((string) $this->affiliate->getKey(), (string) $rank->getKey());

            $this->affiliate->refresh();
            expect($this->affiliate->rank_id)->toBe($rank->id);

            $history = AffiliateRankHistory::where('affiliate_id', $this->affiliate->id)->first();
            expect($history)->not->toBeNull();
            expect($history->to_rank_id)->toBe($rank->id);
            expect($history->reason)->toBe(RankQualificationReason::Manual);
        });

        test('can remove rank by assigning null', function (): void {
            $rank = AffiliateRank::create([
                'name' => 'Temp Rank',
                'slug' => 'temp-rank',
                'level' => 1,
                'min_personal_sales' => 0,
                'min_team_sales' => 0,
                'commission_rate_basis_points' => 0,
                'min_active_downlines' => 0,
                'currency' => 'USD',
            ]);

            $this->affiliate->update(['rank_id' => $rank->id]);

            $this->service->assignRank((string) $this->affiliate->getKey(), null);

            $this->affiliate->refresh();
            expect($this->affiliate->rank_id)->toBeNull();
        });
    });

    describe('calculateMetrics', function (): void {
        test('calculates personal sales from conversions', function (): void {
            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'METRIC-001',
                'subtotal_minor' => 5000,
                'total_minor' => 5500,
                'value_minor' => 7000,
                'commission_minor' => 550,
                'status' => ApprovedConversion::class,
                'occurred_at' => now()->subDays(5),
            ]);

            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'METRIC-002',
                'subtotal_minor' => 3000,
                'total_minor' => 3300,
                'value_minor' => 4000,
                'commission_minor' => 330,
                'status' => ApprovedConversion::class,
                'occurred_at' => now()->subDays(10),
            ]);

            $metrics = $this->service->calculateMetrics((string) $this->affiliate->getKey());

            expect($metrics)->toHaveKeys([
                'personal_sales',
                'team_sales',
                'active_downlines',
                'lifetime_value',
            ]);
            expect($metrics['personal_sales'])->toBe(11000)
                ->and($metrics['lifetime_value'])->toBe(11000);
        });

        test('respects date range for personal sales', function (): void {
            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'RECENT',
                'subtotal_minor' => 5000,
                'total_minor' => 5000,
                'value_minor' => 7000,
                'commission_minor' => 500,
                'status' => ApprovedConversion::class,
                'occurred_at' => now()->subDays(5),
            ]);

            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'OLD',
                'subtotal_minor' => 10000,
                'total_minor' => 10000,
                'value_minor' => 13000,
                'commission_minor' => 1000,
                'status' => ApprovedConversion::class,
                'occurred_at' => now()->subDays(45),
            ]);

            $metrics = $this->service->calculateMetrics((string) $this->affiliate->getKey());

            expect($metrics['personal_sales'])->toBe(7000);
            expect($metrics['lifetime_value'])->toBe(20000);
        });

        test('uses custom date range', function (): void {
            AffiliateConversion::create([
                'commission_currency' => 'USD',
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'CUSTOM',
                'subtotal_minor' => 5000,
                'total_minor' => 5000,
                'value_minor' => 8500,
                'commission_minor' => 500,
                'status' => ApprovedConversion::class,
                'occurred_at' => now()->subDays(60),
            ]);

            $metrics = $this->service->calculateMetrics((string) $this->affiliate->getKey(), CarbonImmutable::now()->subDays(90));

            expect($metrics['personal_sales'])->toBe(8500);
        });
    });

    describe('fresh metrics', function (): void {
        test('recalculates without manual cache invalidation', function (): void {
            $metrics1 = $this->service->calculateMetrics((string) $this->affiliate->getKey());

            AffiliateConversion::create([
                'affiliate_id' => $this->affiliate->id,
                'affiliate_code' => $this->affiliate->code,
                'order_reference' => 'NEW-CACHE',
                'subtotal_minor' => 5000,
                'total_minor' => 5000,
                'value_minor' => 7000,
                'commission_minor' => 500,
                'commission_currency' => 'USD',
                'status' => ApprovedConversion::class,
                'occurred_at' => now()->subDays(5),
            ]);

            $metrics2 = $this->service->calculateMetrics((string) $this->affiliate->getKey());

            expect($metrics1['personal_sales'])->toBe(0)
                ->and($metrics2['personal_sales'])->toBe(7000);
        });
    });
});

it('qualifies recent same-currency sales without old foreign lifetime valuation and defers other affiliates', function (): void {
    $rank = AffiliateRank::create([
        'name' => 'Recent Sales', 'slug' => 'recent-sales', 'level' => 1,
        'min_personal_sales' => 100, 'min_team_sales' => 0, 'min_active_downlines' => 0,
        'commission_rate_basis_points' => 0, 'currency' => 'USD',
    ]);
    $other = Affiliate::create([
        'code' => 'RANK-DEFER-' . uniqid(), 'name' => 'Deferred Affiliate',
        'status' => Active::class, 'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000, 'currency' => 'USD',
    ]);

    foreach ([
        [$this->affiliate, 'JPY', CarbonImmutable::now()->subDays(60)],
        [$this->affiliate, 'USD', CarbonImmutable::now()->subDay()],
        [$other, 'JPY', CarbonImmutable::now()->subDay()],
    ] as [$affiliate, $currency, $date]) {
        AffiliateConversion::create([
            'affiliate_id' => $affiliate->id, 'affiliate_code' => $affiliate->code,
            'commission_currency' => $currency, 'value_minor' => 1000, 'commission_minor' => 100,
            'status' => ApprovedConversion::class, 'occurred_at' => $date,
        ]);
    }

    expect($this->service->evaluate((string) $this->affiliate->getKey())?->id)->toBe($rank->id)
        ->and($this->service->processAllRankUpgrades())->toBe(1)
        ->and($this->affiliate->fresh()->rank_id)->toBe($rank->id)
        ->and($other->fresh()->rank_id)->toBeNull();
});
