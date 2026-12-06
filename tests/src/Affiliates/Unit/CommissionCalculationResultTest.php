<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Commissions\Api\CommissionCalculationResult;

test('preserves commission calculation values, totals and serialization', function (): void {
    $result = new CommissionCalculationResult(
        baseCommissionMinor: 1000,
        volumeBonusMinor: 100,
        promotionBonusMinor: 50,
        finalCommissionMinor: 1150,
        appliedRules: ['rule-1', 'rule-2'],
        metadata: ['order_amount' => 10000],
    );

    expect($result->baseCommissionMinor)->toBe(1000)
        ->and($result->finalCommissionMinor)->toBe(1150)
        ->and($result->getTotalBonusMinor())->toBe(150)
        ->and($result->hasBonus())->toBeTrue()
        ->and($result->toArray())->toBe([
            'base_commission_minor' => 1000,
            'volume_bonus_minor' => 100,
            'promotion_bonus_minor' => 50,
            'final_commission_minor' => 1150,
            'applied_rules' => ['rule-1', 'rule-2'],
            'metadata' => ['order_amount' => 10000],
        ]);
});

test('detects volume-only and zero bonus amounts', function (): void {
    $volume = new CommissionCalculationResult(
        baseCommissionMinor: 1000,
        volumeBonusMinor: 100,
        promotionBonusMinor: 0,
        finalCommissionMinor: 1100,
    );
    $none = new CommissionCalculationResult(
        baseCommissionMinor: 1000,
        volumeBonusMinor: 0,
        promotionBonusMinor: 0,
        finalCommissionMinor: 1000,
    );

    expect($volume->getTotalBonusMinor())->toBe(100)
        ->and($volume->hasBonus())->toBeTrue()
        ->and($none->getTotalBonusMinor())->toBe(0)
        ->and($none->hasBonus())->toBeFalse();
});
