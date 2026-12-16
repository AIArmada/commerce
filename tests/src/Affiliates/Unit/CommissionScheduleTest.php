<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionSchedule;
use Brick\Math\Exception\IntegerOverflowException;

it('prices and replays accepted schedules exactly across the integer range', function (): void {
    $schedule = new CommissionSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 10000,
        baseType: CommissionType::Percentage,
        baseValue: 10000,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
    );

    expect($schedule->evaluate(PHP_INT_MAX))->toBe(['base' => PHP_INT_MAX, 'volume' => 0, 'promotion' => 0, 'final' => PHP_INT_MAX])
        ->and(CommissionSchedule::fromArray($schedule->toArray())->evaluate(9007199254740993)['final'])->toBe(9007199254740993);
});

it('rounds signed percentage and multiplier promotion terms without floats', function (): void {
    $schedule = new CommissionSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 10000,
        baseType: CommissionType::Percentage,
        baseValue: 10000,
        tierRate: null,
        promotions: [['type' => 'percentage', 'value' => 5000], ['type' => 'multiplier', 'value' => 50]],
        minimum: 0,
        maximum: null,
    );

    expect($schedule->evaluate(9007199254740993))->toBe(['base' => 9007199254740993, 'volume' => 0, 'promotion' => 0, 'final' => 9007199254740993]);

    $half = new CommissionSchedule(CommissionType::Percentage, 5000, CommissionType::Percentage, 5000, null, [], 0, null);

    expect($half->evaluate(3)['final'])->toBe(2);
});

it('rejects unrepresentable uncapped obligations and honors an explicit financial cap', function (): void {
    $promotion = [['type' => 'flat', 'value' => 1]];
    $uncapped = new CommissionSchedule(CommissionType::Percentage, 10000, CommissionType::Percentage, 10000, null, $promotion, 0, null);
    $capped = new CommissionSchedule(CommissionType::Percentage, 10000, CommissionType::Percentage, 10000, null, $promotion, 0, 5000);

    expect(fn (): array => $uncapped->evaluate(PHP_INT_MAX))->toThrow(IntegerOverflowException::class);
    expect($capped->evaluate(PHP_INT_MAX)['final'])->toBe(5000);
});
