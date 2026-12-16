<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Conversions\Actions\ReverseAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\States\Active;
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
        ->and($second->budget_committed_minor)->toBe(500)
        ->and($second->metadata['budget_exhausted'] ?? false)->toBeTrue()
        ->and($second->metadata['budget_shortfall_minor'] ?? null)->toBe(500);

    $commitment = AffiliateBudgetCommitment::query()
        ->where('scope_type', 'program')
        ->where('program_id', (string) $program->getKey())
        ->first();

    expect($commitment->outstandingMinor())->toBe(1500);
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
