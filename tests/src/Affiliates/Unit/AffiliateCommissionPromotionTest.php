<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;

describe('AffiliateCommissionPromotion Model', function (): void {
    test('appliesToAffiliate returns false when promotion not active', function (): void {
        $affiliate = Affiliate::create([
            'code' => 'PROMO' . uniqid(),
            'name' => 'Promo Test Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        $promotion = AffiliateCommissionPromotion::create([
            'name' => 'Inactive Promo',
            'bonus_type' => 'percentage',
            'bonus_value' => 500,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addWeek(),
        ]);

        expect($promotion->appliesToAffiliate($affiliate->id))->toBeFalse();
    });

    test('calculateBonus returns zero for unknown type', function (): void {
        $promotion = AffiliateCommissionPromotion::create([
            'name' => 'Unknown Type Promo',
            'bonus_type' => 'unknown',
            'bonus_value' => 1000,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
        ]);

        $bonus = $promotion->calculateBonus(5000);
        expect($bonus)->toBe(0);
    });

    test('persists conditions and immutable dates', function (): void {
        $conditions = [
            'min_order_value' => 10000,
            'product_categories' => ['electronics', 'clothing'],
            'new_customers_only' => true,
        ];

        $promotion = AffiliateCommissionPromotion::create([
            'name' => 'Conditional Promo',
            'bonus_type' => 'percentage',
            'bonus_value' => 1000,
            'conditions' => $conditions,
            'starts_at' => '2024-12-01 00:00:00',
            'ends_at' => '2024-12-31 23:59:59',
        ]);

        $promotion->refresh();

        expect($promotion->conditions)->toEqual($conditions);
        expect($promotion->starts_at)->toBeInstanceOf(CarbonImmutable::class);
        expect($promotion->ends_at)->toBeInstanceOf(CarbonImmutable::class);
        expect($promotion->starts_at->format('Y-m-d'))->toBe('2024-12-01');
        expect($promotion->ends_at->format('Y-m-d'))->toBe('2024-12-31');
    });
});
