<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Conversions\Actions\ReverseAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;

function budgetAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => "Budget Test {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function budgetProgramWithCeiling(string $slug, int $ceilingMinor): array
{
    $program = AffiliateProgram::create([
        'name' => 'Budget ' . $slug,
        'slug' => $slug,
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => $ceilingMinor,
        ],
    ]);
    $admin->activate($versionId, CarbonImmutable::now()->subDay());

    return [$program, $versionId];
}

function recordBudgetConversion(Affiliate $affiliate, AffiliateProgram $program, string $reference): AffiliateConversion
{
    AffiliateProgramMembership::query()->createOrFirst([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
    ], [
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(2),
        'approved_at' => CarbonImmutable::now()->subDay(),
    ]);

    $cart = app('cart')->getCurrentCart();
    $data = app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => $reference,
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ]);

    return AffiliateConversion::query()->findOrFail($data->id);
}

test('budget ceilings commit liability and exhausted conversions keep earned entitlement visible', function (): void {
    [$program] = budgetProgramWithCeiling('budget-program-a', 1500);
    $affiliate = budgetAffiliate('BUD001');

    $first = recordBudgetConversion($affiliate, $program, 'BUD-001');

    expect($first->commission_minor)->toBe(1000)
        ->and($first->budget_committed_minor)->toBe(1000);

    $second = recordBudgetConversion($affiliate, $program, 'BUD-002');

    expect($second->commission_minor)->toBe(1000)
        ->and($second->budget_committed_minor)->toBe(0)
        ->and($second->metadata['budget_exhausted'] ?? false)->toBeTrue()
        ->and($second->metadata['budget_shortfall_minor'] ?? null)->toBe(1000);

    $commitment = AffiliateBudgetCommitment::query()
        ->where('scope_type', 'program')
        ->where('program_id', (string) $program->getKey())
        ->first();

    expect($commitment->outstandingMinor())->toBe(1000);
});

test('reversing a conversion releases its budget commitment', function (): void {
    [$program] = budgetProgramWithCeiling('budget-program-b', 1000);
    $affiliate = budgetAffiliate('BUD002');

    $first = recordBudgetConversion($affiliate, $program, 'BUD-003');

    expect($first->budget_committed_minor)->toBe(1000);

    app(ReverseAffiliateConversion::class)->handle($first->fresh(), 'refund');

    $commitment = AffiliateBudgetCommitment::query()
        ->where('scope_type', 'program')
        ->where('program_id', (string) $program->getKey())
        ->first();

    expect($commitment->outstandingMinor())->toBe(0)
        ->and($first->fresh()->budget_committed_minor)->toBe(0);

    $second = recordBudgetConversion($affiliate, $program, 'BUD-004');

    expect($second->budget_committed_minor)->toBe(1000)
        ->and($second->metadata['budget_exhausted'] ?? false)->toBeFalse();
});

test('programless budgets are independently committed for tenants and global records', function (): void {
    config(['affiliates.owner.enabled' => true, 'affiliates.owner.include_global' => true, 'affiliates.owner.auto_assign_on_create' => true]);
    $first = User::factory()->create();
    $second = User::factory()->create();
    $at = CarbonImmutable::now();
    $terms = ['currency' => 'USD', 'program_minor' => 1000, 'campaigns' => ['shared-campaign' => 1000]];
    $commit = function (?User $owner, string $code) use ($at, $terms): array {
        return OwnerContext::withOwner($owner, function () use ($code, $at, $terms): array {
            $affiliate = budgetAffiliate($code);

            return app(BudgetCommitmentGuard::class)->commitForConversion(null, (string) $affiliate->getKey(), 'shared-campaign', 'USD', 1000, $at, $terms);
        });
    };

    $global = $commit(null, 'BUD-GLOBAL');
    $a = $commit($first, 'BUD-TENANT-A');
    $b = $commit($second, 'BUD-TENANT-B');

    expect($global['committed_minor'])->toBe(1000)
        ->and($a['committed_minor'])->toBe(1000)
        ->and($b['committed_minor'])->toBe(1000)
        ->and(array_unique([$global['commitment_id'], $a['commitment_id'], $b['commitment_id']]))->toHaveCount(3);

    foreach ([[$first, $a], [$second, $b]] as [$owner, $result]) {
        OwnerContext::withOwner($owner, function () use ($result): void {
            $commitment = AffiliateBudgetCommitment::query()->forOwner()->findOrFail($result['commitment_id']);
            expect($commitment->outstandingMinor())->toBe(1000)
                ->and(AffiliateBudgetCommitment::query()->forOwner()->where('scope_type', 'campaign')->sole()->outstandingMinor())->toBe(1000);
        });
    }
});
