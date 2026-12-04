<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramTier;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

describe('AffiliateProgramTier Model', function (): void {
    it('can be created with required fields', function (): void {
        $program = AffiliateProgram::create([
            'name' => 'Test Program',
            'slug' => 'test-prog-tier-' . uniqid(),
            'status' => ProgramStatus::Active,
            'default_commission_rate_basis_points' => 1000,
            'currency' => 'USD',
        ]);

        $tier = AffiliateProgramTier::create([
            'program_id' => $program->id,
            'name' => 'Gold Tier',
            'level' => '1',
            'commission_rate_basis_points' => '1500',
            'min_conversions' => '100',
            'min_revenue' => '50000',
            'benefits' => [
                'dedicated_support' => true,
                'priority_payouts' => true,
                'exclusive_products' => ['SKU001', 'SKU002'],
            ],
        ]);

        $tier->refresh();

        expect($tier)->toBeInstanceOf(AffiliateProgramTier::class)
            ->and($tier->name)->toBe('Gold Tier')
            ->and($tier->level)->toBe(1)
            ->and($tier->commission_rate_basis_points)->toBe(1500)
            ->and($tier->min_conversions)->toBe(100)
            ->and($tier->min_revenue)->toBe(50000)
            ->and($tier->program())->toBeInstanceOf(BelongsTo::class)
            ->and($tier->program->id)->toBe($program->id)
            ->and($tier->memberships())->toBeInstanceOf(HasMany::class)
            ->and($tier->benefits)->toEqual([
                'dedicated_support' => true,
                'priority_payouts' => true,
                'exclusive_products' => ['SKU001', 'SKU002'],
            ]);
    });

    it('calculates commission rate percentage', function (): void {
        $program = AffiliateProgram::create([
            'name' => 'Test Program',
            'slug' => 'test-prog-tier4-' . uniqid(),
            'status' => ProgramStatus::Active,
            'default_commission_rate_basis_points' => 1000,
            'currency' => 'USD',
        ]);

        $tier = AffiliateProgramTier::create([
            'program_id' => $program->id,
            'name' => 'Premium Tier',
            'level' => 1,
            'commission_rate_basis_points' => 2000,
            'min_conversions' => 200,
            'min_revenue' => 100000,
        ]);

        expect($tier->getCommissionRatePercentage())->toBe(20.0);
    });

    it('uses correct table name from config', function (): void {
        $tier = new AffiliateProgramTier;
        expect($tier->getTable())->toBe('affiliate_program_tiers');
    });
});
