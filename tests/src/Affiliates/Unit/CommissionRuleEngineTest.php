<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionCalculationResult;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

test('CommissionRuleCalculation calculate returns CommissionCalculationResult', function (): void {
    $engine = app(CommissionRuleCalculation::class);

    $affiliate = Affiliate::create([
        'code' => 'ENGINE001',
        'name' => 'Engine Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $result = $engine->calculate((string) $affiliate->getKey(), 10000);

    expect($result)->toBeInstanceOf(CommissionCalculationResult::class);
    expect($result->baseCommissionMinor)->toBe(1000);
});

test('CommissionRuleCalculation uses neutral revenue for volume tiers', function (): void {
    $engine = app(CommissionRuleCalculation::class);

    $affiliate = Affiliate::create([
        'code' => 'ENGINE003',
        'name' => 'Volume Tier Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    AffiliateVolumeTier::create([
        'name' => 'Neutral Revenue Tier',
        'min_volume_minor' => 10000,
        'max_volume_minor' => null,
        'commission_rate_basis_points' => 1500,
        'period' => 'monthly',
        'currency' => 'USD',
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'order_reference' => 'ENGINE-VOLUME-001',
        'total_minor' => 5000,
        'value_minor' => 12000,
        'commission_minor' => 500,
        'commission_currency' => 'USD',
        'status' => QualifiedConversion::class,
        'occurred_at' => now()->startOfMonth(),
    ]);

    $result = $engine->calculate((string) $affiliate->getKey(), 10000);

    expect($result->baseCommissionMinor)->toBe(1000)
        ->and($result->volumeBonusMinor)->toBe(500)
        ->and($result->finalCommissionMinor)->toBe(1500);
});

test('CommissionRuleCalculation getApplicableRules filters rules and always reads current state', function (): void {
    $engine = app(CommissionRuleCalculation::class);

    $affiliate = Affiliate::create([
        'code' => 'ENGINE002',
        'name' => 'Rules Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $active = AffiliateCommissionRule::create([
        'name' => 'Active Rule',
        'conditions' => [],
        'rule_type' => 'product',
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'is_active' => true,
        'priority' => 1,
    ]);

    AffiliateCommissionRule::create([
        'name' => 'Inactive Rule',
        'conditions' => [],
        'rule_type' => 'product',
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'is_active' => false,
        'priority' => 1,
    ]);

    $first = $engine->calculate((string) $affiliate->getKey(), 10000)->appliedRules;

    expect($first)->toBe([$active->id]);

    expect($engine->calculate((string) $affiliate->getKey(), 10000)->appliedRules)->toBe($first);

    AffiliateCommissionRule::create([
        'name' => 'Late Rule',
        'conditions' => [],
        'rule_type' => 'product',
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'is_active' => true,
        'priority' => 1,
    ]);

    expect($engine->calculate((string) $affiliate->getKey(), 10000)->appliedRules)->toHaveCount(2);
});

test('commission quotes do not consume promotion usage', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ENGINE-QUOTE',
        'name' => 'Quote Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $promotion = AffiliateCommissionPromotion::create([
        'name' => 'Single-use bonus',
        'bonus_type' => 'flat',
        'bonus_value' => 200,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDay(),
        'max_uses' => 1,
        'current_uses' => 0,
    ]);

    $engine = app(CommissionRuleCalculation::class);
    $id = (string) $affiliate->getKey();

    expect($engine->quote($id, 10000)->promotionBonusMinor)->toBe(200)
        ->and($engine->quote($id, 10000)->promotionBonusMinor)->toBe(200)
        ->and($promotion->fresh()->current_uses)->toBe(0)
        ->and($engine->calculate($id, 10000)->promotionBonusMinor)->toBe(200)
        ->and($promotion->fresh()->current_uses)->toBe(1)
        ->and($engine->quote($id, 10000)->promotionBonusMinor)->toBe(0);
});

test('program quotes use canonical program terms instead of the global default', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ENGINE-PROGRAM',
        'name' => 'Program Quote Test',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $program = AffiliateProgram::create([
        'name' => 'Managed Program',
        'status' => ProgramStatus::Active,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 2500,
        'cookie_lifetime_days' => 30,
        'currency' => 'USD',
    ]);

    $engine = app(CommissionRuleCalculation::class);
    $id = (string) $affiliate->getKey();
    $context = ['program_id' => (string) $program->getKey()];

    expect($engine->quote($id, 10000, $context)->baseCommissionMinor)->toBe(2500);

    $program->update([
        'commission_type' => CommissionType::Fixed,
        'default_commission_rate_basis_points' => 750,
    ]);

    expect($engine->quote($id, 10000, $context)->baseCommissionMinor)->toBe(750)
        ->and($engine->calculate($id, 10000, $context)->baseCommissionMinor)->toBe(750);

    expect(fn () => $engine->quote($id, 10000, ['program_id' => (string) Str::uuid()]))
        ->toThrow(ModelNotFoundException::class);
});

test('late conversion quotes use occurrence-time rules and promotions', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'ENGINE-LATE',
        'name' => 'Late Event Test',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $at = CarbonImmutable::now()->subWeek();
    AffiliateCommissionRule::create([
        'name' => 'Historical rule',
        'conditions' => [],
        'rule_type' => 'product',
        'commission_type' => 'percentage',
        'commission_value' => 2500,
        'is_active' => true,
        'priority' => 10,
        'starts_at' => $at->subDay(),
        'ends_at' => $at->addDay(),
    ]);

    $promotion = AffiliateCommissionPromotion::create([
        'name' => 'Historical bonus',
        'bonus_type' => 'flat',
        'bonus_value' => 200,
        'starts_at' => $at->subDay(),
        'ends_at' => $at->addDay(),
        'max_uses' => 1,
        'current_uses' => 0,
    ]);

    $engine = app(CommissionRuleCalculation::class);
    $id = (string) $affiliate->getKey();

    expect($engine->quote($id, 10000, occurredAt: $at)->finalCommissionMinor)->toBe(2700)
        ->and($promotion->fresh()->current_uses)->toBe(0)
        ->and($engine->calculate($id, 10000, occurredAt: $at)->finalCommissionMinor)->toBe(2700)
        ->and($promotion->fresh()->current_uses)->toBe(1)
        ->and($engine->quote($id, 10000)->finalCommissionMinor)->toBe(1000);
});


test('delegated commission calculation uses only the authorized merchant program and preserves creator scope', function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', false);
    config()->set('affiliates.owner.auto_assign_on_create', true);

    $creator = User::factory()->create();
    $merchant = User::factory()->create();
    $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => Affiliate::create([
        'code' => 'DELEGATED-ENGINE',
        'name' => 'Delegated commission creator',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]));

    [$program, $rule, $promotion] = OwnerContext::withOwner($merchant, function (): array {
        $program = AffiliateProgram::create([
            'name' => 'Delegated commission program',
            'status' => ProgramStatus::Active,
            'requires_approval' => false,
            'commission_type' => CommissionType::Percentage,
            'default_commission_rate_basis_points' => 2000,
            'currency' => 'USD',
        ]);
        $rule = AffiliateCommissionRule::create([
            'program_id' => $program->id,
            'name' => 'Exact merchant rule',
            'rule_type' => 'program',
            'conditions' => [],
            'priority' => 10,
            'commission_type' => CommissionType::Percentage,
            'commission_value' => 2500,
            'is_active' => true,
        ]);
        $promotion = AffiliateCommissionPromotion::create([
            'program_id' => $program->id,
            'name' => 'Exact merchant bonus',
            'bonus_type' => 'flat',
            'bonus_value' => 200,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'max_uses' => 1,
            'current_uses' => 0,
        ]);

        return [$program, $rule, $promotion];
    });

    $scope = new ProgramParticipationScope('merchant-site', 'merchant-offer', 'affiliate-ledger');
    $grants = app(ProgramParticipationAdministration::class);
    $engine = app(CommissionRuleCalculation::class);
    $context = ['program_id' => $program->id];
    $grant = OwnerContext::withOwner($merchant, fn (): string => $grants->issue($program->id, $affiliate->id, $scope));

    OwnerContext::withOwner($creator, function () use ($affiliate, $program, $scope, $engine, $context, $rule, $grant): void {
        expect(fn () => $engine->quote($affiliate->id, 10000, $context, participation: $scope))->toThrow(AuthorizationException::class);
        app(ProgramEnrollment::class)->join($affiliate->id, $program->id, $scope);

        expect(fn () => $engine->quote($affiliate->id, 10000, $context))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $engine->quote($affiliate->id, 10000, $context, participation: new ProgramParticipationScope('merchant-site', 'other-offer', 'affiliate-ledger')))->toThrow(AuthorizationException::class);

        $quote = $engine->quote($affiliate->id, 10000, $context, participation: $scope);
        expect($quote->finalCommissionMinor)->toBe(2700)
            ->and($quote->appliedRules)->toBe([$rule->id])
            ->and($quote->metadata['participation_grant_id'])->toBe($grant)
            ->and(AffiliateProgram::query()->whereKey($program->id)->exists())->toBeFalse();

        expect($engine->calculate($affiliate->id, 10000, $context, participation: $scope)->finalCommissionMinor)->toBe(2700)
            ->and($engine->quote($affiliate->id, 10000, $context, participation: $scope)->finalCommissionMinor)->toBe(2500)
            ->and(AffiliateProgram::query()->whereKey($program->id)->exists())->toBeFalse();
    });

    OwnerContext::withOwner($merchant, function () use ($promotion, $grants, $grant): void {
        expect($promotion->fresh()->current_uses)->toBe(1)
            ->and($grants->revoke($grant))->toBeTrue();
    });

    OwnerContext::withOwner($creator, fn () => expect(fn () => $engine->quote($affiliate->id, 10000, $context, participation: $scope))->toThrow(AuthorizationException::class));
});
