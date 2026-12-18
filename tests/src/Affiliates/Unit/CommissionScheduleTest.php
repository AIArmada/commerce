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

it('reprices from recorded original basis and revenue with exact intermediate math', function (): void {
    $schedule = new CommissionSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 2000,
        baseType: CommissionType::Percentage,
        baseValue: 1000,
        tierRate: 3000,
        promotions: [['type' => 'flat', 'value' => 100]],
        minimum: 0,
        maximum: null,
        originalBasisMinor: 3000000000,
        originalRevenueMinor: 3000000000,
    );

    expect($schedule->evaluate(3000000000))->toBe(['base' => 300000000, 'volume' => 300000000, 'promotion' => 100, 'final' => 600000100])
        ->and($schedule->reprice(3000000000))->toBe(600000100)
        ->and($schedule->reprice(2000000000))->toBe(400000100)
        ->and($schedule->reprice(0))->toBe(0)
        ->and(CommissionSchedule::fromArray($schedule->toArray())->reprice(2000000000))->toBe(400000100);
});

it('fails closed on aggregate corrections when the original basis differs from revenue', function (): void {
    $schedule = new CommissionSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 1000,
        baseType: CommissionType::Percentage,
        baseValue: 1000,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
        originalBasisMinor: 10000,
        originalRevenueMinor: 31000,
    );

    expect($schedule->evaluate(10000)['final'])->toBe(1000)
        ->and($schedule->reprice(31000))->toBe(1000)
        ->and($schedule->reprice(0))->toBe(0)
        ->and(fn (): int => $schedule->reprice(15500))->toThrow(InvalidArgumentException::class);
});

it('reprices a schedule without recorded originals directly on the corrected revenue', function (): void {
    $schedule = new CommissionSchedule(
        defaultType: CommissionType::Fixed,
        defaultValue: 500,
        baseType: CommissionType::Fixed,
        baseValue: 500,
        tierRate: null,
        promotions: [['type' => 'flat', 'value' => 100]],
        minimum: 0,
        maximum: null,
    );

    expect($schedule->evaluate(10000)['final'])->toBe(600)
        ->and($schedule->reprice(5000))->toBe(600)
        ->and($schedule->reprice(0))->toBe(0);
});

it('rejects tampered accepted schedule terms and invalid bounds', function (): void {
    $schedule = new CommissionSchedule(CommissionType::Percentage, 1000, CommissionType::Percentage, 1000, null, [], 0, null);
    $terms = $schedule->toArray();
    $terms['base_type'] = 'bogus';

    expect(fn (): CommissionSchedule => CommissionSchedule::fromArray($terms))->toThrow(InvalidArgumentException::class)
        ->and(fn (): CommissionSchedule => new CommissionSchedule(CommissionType::Percentage, 1000, CommissionType::Percentage, 1000, null, [], -1, null))->toThrow(InvalidArgumentException::class)
        ->and(fn (): CommissionSchedule => new CommissionSchedule(CommissionType::Percentage, 1000, CommissionType::Percentage, 1000, null, [['type' => 'bogus', 'value' => 1]], 0, null))->toThrow(InvalidArgumentException::class)
        ->and(fn (): CommissionSchedule => new CommissionSchedule(CommissionType::Percentage, 1000, CommissionType::Percentage, 1000, null, [], 0, null, originalBasisMinor: 10000))->toThrow(InvalidArgumentException::class);
});

it('round-trips accepted policy provenance through array form', function (): void {
    $schedule = new CommissionSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 1000,
        baseType: CommissionType::Percentage,
        baseValue: 1000,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
        policyVersionId: 'policy-123',
        ratePolicyFrozen: true,
        ratePolicyCapturedAt: '2026-01-01T00:00:00+00:00',
    );

    expect(CommissionSchedule::fromArray($schedule->toArray())->toArray())->toBe($schedule->toArray());

    $terms = $schedule->toArray();
    $terms['policy_version_id'] = 123;

    expect(fn (): CommissionSchedule => CommissionSchedule::fromArray($terms))->toThrow(InvalidArgumentException::class);
});

it('rejects unrepresentable uncapped obligations and honors an explicit financial cap', function (): void {
    $promotion = [['type' => 'flat', 'value' => 1]];
    $uncapped = new CommissionSchedule(CommissionType::Percentage, 10000, CommissionType::Percentage, 10000, null, $promotion, 0, null);
    $capped = new CommissionSchedule(CommissionType::Percentage, 10000, CommissionType::Percentage, 10000, null, $promotion, 0, 5000);

    expect(fn (): array => $uncapped->evaluate(PHP_INT_MAX))->toThrow(IntegerOverflowException::class);
    expect($capped->evaluate(PHP_INT_MAX)['final'])->toBe(5000);
});
