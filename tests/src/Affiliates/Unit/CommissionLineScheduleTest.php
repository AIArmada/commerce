<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionLineSchedule;

/** @return array{key: string, basis_minor: int, type: CommissionType, value: int, rule_id: string|null} */
function commissionLineScheduleTerm(string $key, int $basisMinor, CommissionType $type, int $value, ?string $ruleId = null): array
{
    return ['key' => $key, 'basis_minor' => $basisMinor, 'type' => $type, 'value' => $value, 'rule_id' => $ruleId];
}

it('applies fixed-rate deduplication, volume bonuses, promotions and bounds once per event', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 500,
        tierRate: 2000,
        promotions: [
            ['type' => 'percentage', 'value' => 1000],
            ['type' => 'flat', 'value' => 100],
            ['type' => 'multiplier', 'value' => 200],
        ],
        minimum: 0,
        maximum: 7000,
        lines: [
            commissionLineScheduleTerm('line-a', 10000, CommissionType::Fixed, 500, 'rule-1'),
            commissionLineScheduleTerm('line-b', 10000, CommissionType::Fixed, 500, 'rule-1'),
            commissionLineScheduleTerm('line-c', 10000, CommissionType::Percentage, 1000, 'rule-2'),
        ],
    );

    $evaluation = $schedule->evaluate();

    expect(array_column($evaluation['lines'], 'base_minor'))->toBe([500, 0, 1000])
        ->and(array_column($evaluation['lines'], 'volume_minor'))->toBe([1500, 1500, 1500])
        ->and($evaluation['base'])->toBe(1500)
        ->and($evaluation['volume'])->toBe(4500)
        ->and($evaluation['promotion'])->toBe(1750)
        ->and($evaluation['final'])->toBe(7000)
        ->and($evaluation['fixed_applied_rule_ids'])->toBe(['rule-1']);
});

it('consumes the fixed default volume budget in line order', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Fixed,
        defaultValue: 300,
        tierRate: 2000,
        promotions: [],
        minimum: 0,
        maximum: null,
        lines: [
            commissionLineScheduleTerm('line-a', 10000, CommissionType::Percentage, 1000),
            commissionLineScheduleTerm('line-b', 10000, CommissionType::Percentage, 1000),
        ],
    );

    $evaluation = $schedule->evaluate();

    expect(array_column($evaluation['lines'], 'volume_minor'))->toBe([1700, 2000])
        ->and($evaluation['final'])->toBe(5700);
});

it('rounds each percentage line half up and applies the minimum only to a nonzero amount', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 0,
        tierRate: null,
        promotions: [],
        minimum: 500,
        maximum: null,
        lines: [
            commissionLineScheduleTerm('line-a', 3, CommissionType::Percentage, 5000),
            commissionLineScheduleTerm('line-b', 1, CommissionType::Percentage, 5000),
        ],
    );

    expect(array_column($schedule->evaluate()['lines'], 'base_minor'))->toBe([2, 1])
        ->and($schedule->evaluate()['final'])->toBe(500);

    $zero = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 0,
        tierRate: null,
        promotions: [],
        minimum: 500,
        maximum: null,
        lines: [commissionLineScheduleTerm('line-a', 10000, CommissionType::Percentage, 0)],
    );

    expect($zero->evaluate()['final'])->toBe(0);
});

it('pays a fixed line at a zero basis on initial pricing but reprices zero corrected revenue to zero', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 0,
        tierRate: null,
        promotions: [['type' => 'flat', 'value' => 100]],
        minimum: 0,
        maximum: null,
        lines: [commissionLineScheduleTerm('line-a', 0, CommissionType::Fixed, 500)],
        originalRevenueMinor: 10000,
    );

    expect($schedule->evaluate()['final'])->toBe(600)
        ->and($schedule->reprice(0))->toBe(0);
});

it('fails closed on mixed-rate aggregate corrections and zeroes a full refund', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 1000,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
        lines: [
            commissionLineScheduleTerm('line-a', 9000, CommissionType::Percentage, 2000),
            commissionLineScheduleTerm('line-b', 9000, CommissionType::Percentage, 500),
        ],
        originalRevenueMinor: 29800,
    );

    expect($schedule->evaluate()['final'])->toBe(2250)
        ->and($schedule->reprice(29800))->toBe(2250)
        ->and($schedule->reprice(0))->toBe(0)
        ->and(fn (): int => $schedule->reprice(14900))->toThrow(InvalidArgumentException::class);
});

it('fails closed when distinct fixed-rate rules make proportional correction ambiguous', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 0,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
        lines: [
            commissionLineScheduleTerm('line-a', 10000, CommissionType::Fixed, 500, 'rule-a'),
            commissionLineScheduleTerm('line-b', 10000, CommissionType::Fixed, 500, 'rule-b'),
        ],
        originalRevenueMinor: 20000,
    );

    expect($schedule->evaluate()['final'])->toBe(1000)
        ->and(fn (): int => $schedule->reprice(10000))->toThrow(InvalidArgumentException::class);
});

it('reprices homogeneous rates proportionally across distinct rules', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 1000,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
        lines: [
            commissionLineScheduleTerm('line-a', 9000, CommissionType::Percentage, 1000, 'rule-a'),
            commissionLineScheduleTerm('line-b', 9000, CommissionType::Percentage, 1000, 'rule-b'),
        ],
        originalRevenueMinor: 18000,
    );

    expect($schedule->evaluate()['final'])->toBe(1800)
        ->and($schedule->reprice(9000))->toBe(900);
});

it('fails closed when the recorded basis differs from revenue', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 1000,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
        lines: [
            commissionLineScheduleTerm('line-a', 9000, CommissionType::Percentage, 1000, 'rule-a'),
            commissionLineScheduleTerm('line-b', 9000, CommissionType::Percentage, 1000, 'rule-a'),
        ],
        originalRevenueMinor: 29800,
    );

    expect($schedule->evaluate()['final'])->toBe(1800)
        ->and($schedule->reprice(29800))->toBe(1800)
        ->and($schedule->reprice(0))->toBe(0)
        ->and(fn (): int => $schedule->reprice(14900))->toThrow(InvalidArgumentException::class);
});

it('conserves the scaled total across lines with deterministic remainder order', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 0,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
        lines: [
            commissionLineScheduleTerm('line-a', 1, CommissionType::Percentage, 10000),
            commissionLineScheduleTerm('line-b', 1, CommissionType::Percentage, 10000),
        ],
        originalRevenueMinor: 2,
    );

    expect($schedule->reprice(1))->toBe(1);

    $weighted = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 0,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
        lines: [
            commissionLineScheduleTerm('line-a', 2, CommissionType::Percentage, 10000),
            commissionLineScheduleTerm('line-b', 1, CommissionType::Percentage, 10000),
        ],
        originalRevenueMinor: 3,
    );

    expect($weighted->reprice(2))->toBe(2);
});

it('reprices large monetary inputs with exact intermediate math', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 0,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
        lines: [
            commissionLineScheduleTerm('line-a', 3000000000, CommissionType::Percentage, 10000),
            commissionLineScheduleTerm('line-b', 3000000000, CommissionType::Percentage, 10000),
        ],
        originalRevenueMinor: 6000000000,
    );

    expect($schedule->reprice(3000000000))->toBe(3000000000);
});

it('round-trips accepted line terms through array form', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 1000,
        tierRate: 1500,
        promotions: [['type' => 'flat', 'value' => 250]],
        minimum: 100,
        maximum: 9000,
        lines: [commissionLineScheduleTerm('line-a', 10000, CommissionType::Fixed, 500, 'rule-1')],
        originalRevenueMinor: 10000,
        policyVersionId: 'policy-123',
        ratePolicyFrozen: true,
        ratePolicyCapturedAt: '2026-01-01T00:00:00+00:00',
    );

    $restored = CommissionLineSchedule::fromArray($schedule->toArray());

    expect($restored->toArray())->toBe($schedule->toArray())
        ->and($restored->evaluate())->toBe($schedule->evaluate())
        ->and($restored->reprice(5000))->toBe($schedule->reprice(5000));
});

it('rejects tampered or missing accepted line terms', function (): void {
    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 1000,
        tierRate: 1500,
        promotions: [['type' => 'flat', 'value' => 250]],
        minimum: 100,
        maximum: 9000,
        lines: [
            commissionLineScheduleTerm('line-a', 10000, CommissionType::Percentage, 1000, 'rule-1'),
            commissionLineScheduleTerm('line-b', 5000, CommissionType::Percentage, 500),
        ],
        originalRevenueMinor: 31000,
    );
    $valid = $schedule->toArray();

    $tampered = static function (callable $mutate) use ($valid): array {
        $terms = $valid;
        $mutate($terms);

        return $terms;
    };

    $cases = [
        $tampered(static function (array &$terms): void {
            unset($terms['mode']);
        }),
        $tampered(static function (array &$terms): void {
            $terms['mode'] = 'aggregate';
        }),
        $tampered(static function (array &$terms): void {
            unset($terms['lines']);
        }),
        $tampered(static function (array &$terms): void {
            $terms['lines'][0]['basis_minor'] = -1;
        }),
        $tampered(static function (array &$terms): void {
            $terms['lines'][0]['basis_minor'] = '10000';
        }),
        $tampered(static function (array &$terms): void {
            $terms['lines'][0]['commission_type'] = 'bogus';
        }),
        $tampered(static function (array &$terms): void {
            $terms['lines'][0]['commission_value'] = 10.5;
        }),
        $tampered(static function (array &$terms): void {
            unset($terms['lines'][0]['rule_id']);
        }),
        $tampered(static function (array &$terms): void {
            $terms['lines'][1]['key'] = $terms['lines'][0]['key'];
        }),
        $tampered(static function (array &$terms): void {
            $terms['promotions'] = [['type' => 'bogus', 'value' => 1]];
        }),
        $tampered(static function (array &$terms): void {
            $terms['promotions'] = [['type' => 'flat', 'value' => '100']];
        }),
        $tampered(static function (array &$terms): void {
            $terms['minimum'] = -1;
        }),
        $tampered(static function (array &$terms): void {
            $terms['maximum'] = -5;
        }),
        $tampered(static function (array &$terms): void {
            $terms['default_value'] = '1000';
        }),
        $tampered(static function (array &$terms): void {
            $terms['tier_rate'] = '1500';
        }),
        $tampered(static function (array &$terms): void {
            unset($terms['maximum']);
        }),
        $tampered(static function (array &$terms): void {
            $terms['original_revenue_minor'] = '31000';
        }),
        $tampered(static function (array &$terms): void {
            $terms['policy_version_id'] = '';
        }),
        $tampered(static function (array &$terms): void {
            $terms['rate_policy_frozen'] = 'yes';
        }),
    ];

    foreach ($cases as $terms) {
        expect(fn (): CommissionLineSchedule => CommissionLineSchedule::fromArray($terms))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(fn (): int => CommissionLineSchedule::fromArray($tampered(static function (array &$terms): void {
        unset($terms['original_revenue_minor']);
    }))->reprice(15500))->toThrow(InvalidArgumentException::class)
        ->and(fn (): int => CommissionLineSchedule::fromArray($tampered(static function (array &$terms): void {
            $terms['original_revenue_minor'] = 0;
        }))->reprice(15500))->toThrow(InvalidArgumentException::class)
        ->and(fn (): CommissionLineSchedule => $schedule->withOriginalRevenue(-1))->toThrow(InvalidArgumentException::class);
});
