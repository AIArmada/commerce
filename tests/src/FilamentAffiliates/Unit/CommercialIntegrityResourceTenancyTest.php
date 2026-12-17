<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateBudgetCommitmentResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', false);
});

it('scopes program policy version queries and writes by program owner', function (): void {
    $ownerA = User::create([
        'name' => 'Policy Owner A',
        'email' => 'policy-owner-a@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::create([
        'name' => 'Policy Owner B',
        'email' => 'policy-owner-b@example.com',
        'password' => 'secret',
    ]);

    $draftFor = function (User $owner, string $slug): string {
        return OwnerContext::withOwner($owner, function () use ($owner, $slug): string {
            $program = AffiliateProgram::create([
                'name' => 'Scoped Program ' . $slug,
                'slug' => $slug,
                'status' => ProgramStatus::Active,
                'commission_type' => CommissionType::Percentage,
                'default_commission_rate_basis_points' => 1000,
                'currency' => 'MYR',
                'requires_approval' => false,
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
            ]);

            return app(ProgramPolicyAdministration::class)->createDraft((string) $program->getKey(), [
                'commission_type' => 'percentage',
                'commission_value' => 2000,
            ]);
        });
    };

    $versionA = $draftFor($ownerA, 'policy-owner-a-program');
    $versionB = $draftFor($ownerB, 'policy-owner-b-program');

    OwnerContext::withOwner($ownerA, function () use ($versionA, $versionB): void {
        $ids = AffiliateProgramPolicyVersionResource::getEloquentQuery()->pluck('id')->all();

        expect($ids)->toContain($versionA)
            ->and($ids)->not->toContain($versionB)
            ->and(AffiliateProgramPolicyVersionResource::getEloquentQuery()->whereKey($versionB)->first())->toBeNull()
            ->and(AffiliateProgramPolicyVersionResource::canEdit(new AffiliateProgramPolicyVersion))->toBeFalse()
            ->and(AffiliateProgramPolicyVersionResource::canDelete(new AffiliateProgramPolicyVersion))->toBeFalse();

        expect(fn () => AffiliateProgramPolicyVersion::query()
            ->withoutGlobalScope('program_owner')
            ->whereKey($versionB)
            ->firstOrFail()
            ->update(['status' => 'active']))
            ->toThrow(AuthorizationException::class);
    });
});

it('scopes customer assignment, budget commitment, and discrepancy resources to the tenant owner', function (): void {
    $ownerA = User::create([
        'name' => 'Assignment Owner A',
        'email' => 'assignment-owner-a@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::create([
        'name' => 'Assignment Owner B',
        'email' => 'assignment-owner-b@example.com',
        'password' => 'secret',
    ]);

    $makeAssignment = static fn (User $owner): AffiliateCustomerAssignment => AffiliateCustomerAssignment::query()->forceCreate([
        'affiliate_id' => Str::uuid()->toString(),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
        'customer_type' => User::class,
        'customer_id' => (string) Str::uuid(),
        'status' => 'active',
        'assigned_at' => now()->subDay(),
        'conversions_used' => 0,
        'consent' => [
            'given_at' => now()->subDay()->toIso8601String(),
            'source' => 'host-checkout',
        ],
    ]);
    $makeCommitment = static fn (User $owner): AffiliateBudgetCommitment => AffiliateBudgetCommitment::query()->forceCreate([
        'scope_type' => 'program',
        'scope_key' => (string) Str::uuid(),
        'currency' => 'MYR',
        'period_start' => now()->toDateString(),
        'period_end' => now()->addMonth()->toDateString(),
        'period_type' => 'monthly',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);
    $makeDiscrepancy = static fn (User $owner): AffiliateReconciliationDiscrepancy => AffiliateReconciliationDiscrepancy::query()->forceCreate([
        'kind' => 'missing_conversion',
        'status' => 'open',
        'idempotency_key' => hash('sha256', (string) Str::uuid()),
        'evidence_hash' => hash('sha256', (string) Str::uuid()),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);

    $assignmentA = $makeAssignment($ownerA);
    $assignmentB = $makeAssignment($ownerB);
    $commitmentA = $makeCommitment($ownerA);
    $commitmentB = $makeCommitment($ownerB);
    $discrepancyA = $makeDiscrepancy($ownerA);
    $discrepancyB = $makeDiscrepancy($ownerB);

    OwnerContext::withOwner($ownerA, function () use ($assignmentA, $commitmentA, $discrepancyA): void {
        expect(AffiliateCustomerAssignmentResource::getEloquentQuery()->pluck('id')->all())->toBe([(string) $assignmentA->getKey()])
            ->and(AffiliateBudgetCommitmentResource::getEloquentQuery()->pluck('id')->all())->toBe([(string) $commitmentA->getKey()])
            ->and(AffiliateReconciliationDiscrepancyResource::getEloquentQuery()->pluck('id')->all())->toBe([(string) $discrepancyA->getKey()])
            ->and(AffiliateCustomerAssignmentResource::canCreate())->toBeFalse()
            ->and(AffiliateCustomerAssignmentResource::canEdit($assignmentA))->toBeFalse()
            ->and(AffiliateCustomerAssignmentResource::canDelete($assignmentA))->toBeFalse()
            ->and(AffiliateBudgetCommitmentResource::canCreate())->toBeFalse()
            ->and(AffiliateBudgetCommitmentResource::canEdit($commitmentA))->toBeFalse()
            ->and(AffiliateBudgetCommitmentResource::canDelete($commitmentA))->toBeFalse()
            ->and(AffiliateReconciliationDiscrepancyResource::canCreate())->toBeFalse()
            ->and(AffiliateReconciliationDiscrepancyResource::canEdit($discrepancyA))->toBeFalse()
            ->and(AffiliateReconciliationDiscrepancyResource::canDelete($discrepancyA))->toBeFalse();
    });
});
