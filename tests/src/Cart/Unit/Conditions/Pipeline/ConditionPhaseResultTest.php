<?php

declare(strict_types=1);

use AIArmada\Cart\Conditions\Enums\ConditionPhase;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPhaseResult;

it('preserves phase amounts and serializes them exactly', function (ConditionPhase $phase, int $base, int $final, int $adjustment, int $applied, string $label): void {
    $result = new ConditionPhaseResult(
        phase: $phase,
        baseAmount: $base,
        finalAmount: $final,
        adjustment: $adjustment,
        appliedConditions: $applied,
    );

    expect($result->phase)->toBe($phase)
        ->and($result->baseAmount)->toBe($base)
        ->and($result->finalAmount)->toBe($final)
        ->and($result->adjustment)->toBe($adjustment)
        ->and($result->appliedConditions)->toBe($applied)
        ->and($result->toArray())->toBe([
            'phase' => $label,
            'base_amount' => $base,
            'final_amount' => $final,
            'adjustment' => $adjustment,
            'applied_conditions' => $applied,
        ]);
})->with([
    'tax' => [ConditionPhase::TAX, 10000, 10500, 500, 2, 'tax'],
    'item discount' => [ConditionPhase::ITEM_DISCOUNT, 20000, 18000, -2000, 1, 'item_discount'],
    'payment' => [ConditionPhase::PAYMENT, 5000, 5500, 500, 3, 'payment'],
    'shipping' => [ConditionPhase::SHIPPING, 0, 1000, 1000, 1, 'shipping'],
    'no applied tax' => [ConditionPhase::TAX, 1000, 1000, 0, 0, 'tax'],
    'negative adjustment' => [ConditionPhase::ITEM_DISCOUNT, 10000, 5000, -5000, 1, 'item_discount'],
    'grand total' => [ConditionPhase::GRAND_TOTAL, 50000, 50000, 0, 0, 'grand_total'],
]);
