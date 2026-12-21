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
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource\Pages\ListAffiliateCustomerAssignments;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateBudgetCommitmentResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource\Pages\ListAffiliateReconciliationDiscrepancies;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource\Pages\ListAffiliateProgramPolicyVersions;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

    $makeAssignment = static fn (User $owner): AffiliateCustomerAssignment => OwnerContext::withOwner($owner, static fn (): AffiliateCustomerAssignment => AffiliateCustomerAssignment::query()->forceCreate([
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
    ]));
    $makeCommitment = static fn (User $owner): AffiliateBudgetCommitment => OwnerContext::withOwner($owner, static fn (): AffiliateBudgetCommitment => AffiliateBudgetCommitment::query()->forceCreate([
        'scope_type' => 'program',
        'scope_key' => (string) Str::uuid(),
        'currency' => 'MYR',
        'period_start' => now()->toDateString(),
        'period_end' => now()->addMonth()->toDateString(),
        'period_type' => 'monthly',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]));
    $makeDiscrepancy = static fn (User $owner): AffiliateReconciliationDiscrepancy => OwnerContext::withOwner($owner, static fn (): AffiliateReconciliationDiscrepancy => AffiliateReconciliationDiscrepancy::query()->forceCreate([
        'kind' => 'missing_conversion',
        'status' => 'open',
        'idempotency_key' => hash('sha256', (string) Str::uuid()),
        'evidence_hash' => hash('sha256', (string) Str::uuid()),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]));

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

it('scopes program policy versions to the Filament tenant through the program owner', function (): void {
    $ownerA = User::create([
        'name' => 'Tenant Policy Owner A',
        'email' => 'tenant-policy-owner-a@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::create([
        'name' => 'Tenant Policy Owner B',
        'email' => 'tenant-policy-owner-b@example.com',
        'password' => 'secret',
    ]);

    $draftFor = function (User $owner, string $slug): string {
        return OwnerContext::withOwner($owner, function () use ($owner, $slug): string {
            $program = AffiliateProgram::create([
                'name' => 'Tenant Policy Program ' . $slug,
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

    $versionA = $draftFor($ownerA, 'tenant-policy-owner-a-program');
    $versionB = $draftFor($ownerB, 'tenant-policy-owner-b-program');

    $panel = Panel::make()
        ->id('policy-tenant-test')
        ->path('policy-tenant-test')
        ->tenant(User::class)
        ->resources([AffiliateProgramPolicyVersionResource::class]);

    Filament::setCurrentPanel($panel);

    try {
        Filament::setTenant($ownerA, true);

        OwnerContext::withOwner($ownerA, function () use ($versionA, $versionB): void {
            $ids = AffiliateProgramPolicyVersionResource::getEloquentQuery()->pluck('id')->all();

            expect($ids)->toContain($versionA)
                ->and($ids)->not->toContain($versionB)
                ->and(AffiliateProgramPolicyVersionResource::getEloquentQuery()->whereKey($versionB)->first())->toBeNull();
        });
    } finally {
        Filament::setTenant(null);
        Filament::setCurrentPanel(null);
    }
});

it('fails closed on foreign activate, terminate, and resolve table actions', function (): void {
    $ownerA = User::create([
        'name' => 'Action Owner A',
        'email' => 'action-owner-a@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::create([
        'name' => 'Action Owner B',
        'email' => 'action-owner-b@example.com',
        'password' => 'secret',
    ]);

    foreach (['affiliate-program-policy-version.viewAny', 'affiliate-program-policy-version.view', 'affiliate-program-policy-version.update', 'affiliate-customer-assignment.viewAny', 'affiliate-customer-assignment.view', 'affiliate-customer-assignment.update', 'affiliate-reconciliation-discrepancy.viewAny', 'affiliate-reconciliation-discrepancy.view', 'affiliate-reconciliation-discrepancy.update'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $ownerA->givePermissionTo(['affiliate-program-policy-version.viewAny', 'affiliate-program-policy-version.view', 'affiliate-program-policy-version.update', 'affiliate-customer-assignment.viewAny', 'affiliate-customer-assignment.view', 'affiliate-customer-assignment.update', 'affiliate-reconciliation-discrepancy.viewAny', 'affiliate-reconciliation-discrepancy.view', 'affiliate-reconciliation-discrepancy.update']);

    $draftFor = function (User $owner, string $slug): string {
        return OwnerContext::withOwner($owner, function () use ($owner, $slug): string {
            $program = AffiliateProgram::create([
                'name' => 'Action Program ' . $slug,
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

    $versionA = $draftFor($ownerA, 'action-owner-a-program');
    $versionB = $draftFor($ownerB, 'action-owner-b-program');

    $assignmentA = OwnerContext::withOwner($ownerA, static fn (): AffiliateCustomerAssignment => AffiliateCustomerAssignment::query()->forceCreate([
        'affiliate_id' => Str::uuid()->toString(),
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
        'customer_type' => User::class,
        'customer_id' => (string) Str::uuid(),
        'status' => 'active',
        'assigned_at' => now()->subDay(),
        'conversions_used' => 0,
        'consent' => ['given_at' => now()->subDay()->toIso8601String(), 'source' => 'host-checkout'],
    ]));
    $assignmentB = OwnerContext::withOwner($ownerB, static fn (): AffiliateCustomerAssignment => AffiliateCustomerAssignment::query()->forceCreate([
        'affiliate_id' => Str::uuid()->toString(),
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => $ownerB->getKey(),
        'customer_type' => User::class,
        'customer_id' => (string) Str::uuid(),
        'status' => 'active',
        'assigned_at' => now()->subDay(),
        'conversions_used' => 0,
        'consent' => ['given_at' => now()->subDay()->toIso8601String(), 'source' => 'host-checkout'],
    ]));
    $discrepancyA = OwnerContext::withOwner($ownerA, static fn (): AffiliateReconciliationDiscrepancy => AffiliateReconciliationDiscrepancy::query()->forceCreate([
        'kind' => 'missing_conversion',
        'status' => 'open',
        'idempotency_key' => hash('sha256', (string) Str::uuid()),
        'evidence_hash' => hash('sha256', (string) Str::uuid()),
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
    ]));
    $discrepancyB = OwnerContext::withOwner($ownerB, static fn (): AffiliateReconciliationDiscrepancy => AffiliateReconciliationDiscrepancy::query()->forceCreate([
        'kind' => 'missing_conversion',
        'status' => 'open',
        'idempotency_key' => hash('sha256', (string) Str::uuid()),
        'evidence_hash' => hash('sha256', (string) Str::uuid()),
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => $ownerB->getKey(),
    ]));

    $this->actingAs($ownerA);

    OwnerContext::withOwner($ownerA, function () use ($versionB, $assignmentB, $discrepancyB): void {
        $policyList = Livewire::test(ListAffiliateProgramPolicyVersions::class);

        expect(fn () => $policyList->callTableAction('activate', $versionB))
            ->toThrow(ActionNotResolvableException::class);

        $assignmentList = Livewire::test(ListAffiliateCustomerAssignments::class);

        expect(fn () => $assignmentList->callTableAction('terminate', $assignmentB, ['reason' => 'foreign attempt']))
            ->toThrow(ActionNotResolvableException::class);

        $discrepancyList = Livewire::test(ListAffiliateReconciliationDiscrepancies::class);

        expect(fn () => $discrepancyList->callTableAction('resolve', $discrepancyB))
            ->toThrow(ActionNotResolvableException::class);
    });

    expect(AffiliateProgramPolicyVersion::query()->withoutGlobalScope('program_owner')->whereKey($versionB)->firstOrFail()->status)->toBe('draft')
        ->and($assignmentB->fresh()->status)->toBe('active')
        ->and($discrepancyB->fresh()->status)->toBe('open');
});

it('fails closed on tenant panels without a tenant or with a mismatched owner context', function (): void {

    $ownerA = User::create([
        'name' => 'FailClosed Owner A',
        'email' => 'failclosed-owner-a@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::create([
        'name' => 'FailClosed Owner B',
        'email' => 'failclosed-owner-b@example.com',
        'password' => 'secret',
    ]);

    $draftFor = function (User $owner, string $slug): string {
        return OwnerContext::withOwner($owner, function () use ($owner, $slug): string {
            $program = AffiliateProgram::create([
                'name' => 'FailClosed Program ' . $slug,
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

    $versionA = $draftFor($ownerA, 'failclosed-owner-a-program');
    $versionB = $draftFor($ownerB, 'failclosed-owner-b-program');

    config()->set('affiliates.owner.enabled', false);

    $panel = Panel::make()
        ->id('policy-failclosed-test')
        ->path('policy-failclosed-test')
        ->tenant(User::class)
        ->resources([AffiliateProgramPolicyVersionResource::class]);

    Filament::setCurrentPanel($panel);

    try {
        Filament::setTenant($ownerA, true);

        OwnerContext::withOwner($ownerA, function () use ($versionA, $versionB): void {
            $ids = AffiliateProgramPolicyVersionResource::getEloquentQuery()->pluck('id')->all();

            expect($ids)->toContain($versionA)
                ->and($ids)->not->toContain($versionB);
        });

        Filament::setTenant(null);

        OwnerContext::withOwner($ownerA, function (): void {
            expect(AffiliateProgramPolicyVersionResource::getEloquentQuery()->count())->toBe(0);
        });

        Filament::setTenant($ownerA, true);

        OwnerContext::withOwner($ownerB, function (): void {
            expect(AffiliateProgramPolicyVersionResource::getEloquentQuery()->count())->toBe(0);
        });
    } finally {
        Filament::setTenant(null);
        Filament::setCurrentPanel(null);
    }
});

it('denies foreign program draft creation on a tenant panel', function (): void {

    $ownerA = User::create([
        'name' => 'Draft Owner A',
        'email' => 'draft-owner-a@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::create([
        'name' => 'Draft Owner B',
        'email' => 'draft-owner-b@example.com',
        'password' => 'secret',
    ]);

    foreach (['affiliate-program-policy-version.viewAny', 'affiliate-program-policy-version.view', 'affiliate-program-policy-version.create'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $ownerA->givePermissionTo(['affiliate-program-policy-version.viewAny', 'affiliate-program-policy-version.view', 'affiliate-program-policy-version.create']);

    $programFor = function (User $owner, string $slug): string {
        return OwnerContext::withOwner($owner, function () use ($owner, $slug): string {
            $program = AffiliateProgram::create([
                'name' => 'Draft Program ' . $slug,
                'slug' => $slug,
                'status' => ProgramStatus::Active,
                'commission_type' => CommissionType::Percentage,
                'default_commission_rate_basis_points' => 1000,
                'currency' => 'MYR',
                'requires_approval' => false,
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
            ]);

            return (string) $program->getKey();
        });
    };

    $programA = $programFor($ownerA, 'draft-owner-a-program');
    $programB = $programFor($ownerB, 'draft-owner-b-program');

    config()->set('affiliates.owner.enabled', false);

    $panel = Panel::make()
        ->id('policy-draft-tenant-test')
        ->path('policy-draft-tenant-test')
        ->tenant(User::class)
        ->resources([AffiliateProgramPolicyVersionResource::class]);

    Filament::setCurrentPanel($panel);
    Filament::setTenant($ownerA, true);
    $this->actingAs($ownerA);

    try {
        OwnerContext::withOwner($ownerA, function () use ($programA, $programB): void {
            expect(fn () => AffiliateProgramPolicyVersionResource::assertTenantProgramAccess($programB))
                ->toThrow(HttpException::class)
                ->and(fn () => AffiliateProgramPolicyVersionResource::assertTenantProgramAccess($programA))
                ->not->toThrow(HttpException::class);

            expect(AffiliateProgramPolicyVersion::query()->withoutGlobalScope('program_owner')->where('program_id', $programB)->count())->toBe(0);

            $programField = collect(AffiliateProgramPolicyVersionResource::draftFormSchema())
                ->first(fn ($field): bool => $field instanceof Select && $field->getName() === 'program_id');
            $options = $programField->getOptions();

            expect($options)->toHaveKey($programA)
                ->and($options)->not->toHaveKey($programB);
        });
    } finally {
        Filament::setTenant(null);
        Filament::setCurrentPanel(null);
    }

    OwnerContext::withOwner($ownerA, function () use ($programA): void {
        Livewire::test(ListAffiliateProgramPolicyVersions::class)
            ->callAction('createDraft', [
                'program_id' => $programA,
                'commission_type' => 'percentage',
                'commission_value' => 2000,
            ]);

        expect(AffiliateProgramPolicyVersion::query()->withoutGlobalScope('program_owner')->where('program_id', $programA)->count())->toBe(1);
    });
});

it('rejects malformed program ids at the tenant boundary without a database error', function (): void {
    $ownerA = User::create([
        'name' => 'Malformed Owner A',
        'email' => 'malformed-owner-a@example.com',
        'password' => 'secret',
    ]);

    $panel = Panel::make()
        ->id('policy-malformed-test')
        ->path('policy-malformed-test')
        ->tenant(User::class)
        ->resources([AffiliateProgramPolicyVersionResource::class]);

    Filament::setCurrentPanel($panel);
    Filament::setTenant($ownerA, true);

    try {
        OwnerContext::withOwner($ownerA, function (): void {
            expect(fn () => AffiliateProgramPolicyVersionResource::assertTenantProgramAccess('not-a-uuid'))
                ->toThrow(HttpException::class);
        });
    } finally {
        Filament::setTenant(null);
        Filament::setCurrentPanel(null);
    }
});

it('fails closed without owner exceptions under enabled scope when tenant context is absent or mismatched', function (): void {
    $ownerA = User::create([
        'name' => 'Enabled Owner A',
        'email' => 'enabled-owner-a@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::create([
        'name' => 'Enabled Owner B',
        'email' => 'enabled-owner-b@example.com',
        'password' => 'secret',
    ]);

    $program = OwnerContext::withOwner($ownerA, function () use ($ownerA): AffiliateProgram {
        return AffiliateProgram::create([
            'name' => 'Enabled Scope Program',
            'slug' => 'enabled-scope-program',
            'status' => ProgramStatus::Active,
            'commission_type' => CommissionType::Percentage,
            'default_commission_rate_basis_points' => 1000,
            'currency' => 'MYR',
            'requires_approval' => false,
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
        ]);
    });
    $programId = (string) $program->getKey();
    $versionId = OwnerContext::withOwner($ownerA, fn (): string => app(ProgramPolicyAdministration::class)->createDraft($programId, [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
    ]));

    $panel = Panel::make()
        ->id('policy-enabled-scope-test')
        ->path('policy-enabled-scope-test')
        ->tenant(User::class)
        ->resources([AffiliateProgramPolicyVersionResource::class]);

    $programOptions = function (): array {
        $programField = collect(AffiliateProgramPolicyVersionResource::draftFormSchema())
            ->first(fn ($field): bool => $field instanceof Select && $field->getName() === 'program_id');

        return $programField->getOptions();
    };

    Filament::setCurrentPanel($panel);

    try {
        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

        Filament::setTenant(null);

        expect(AffiliateProgramPolicyVersionResource::getEloquentQuery()->count())->toBe(0)
            ->and(fn () => AffiliateProgramPolicyVersionResource::assertTenantProgramAccess($programId))
            ->toThrow(HttpException::class)
            ->and($programOptions())->toBe([]);

        Filament::setTenant($ownerA, true);

        expect(AffiliateProgramPolicyVersionResource::getEloquentQuery()->count())->toBe(0)
            ->and(fn () => AffiliateProgramPolicyVersionResource::assertTenantProgramAccess($programId))
            ->toThrow(HttpException::class)
            ->and($programOptions())->toBe([]);

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

        expect(AffiliateProgramPolicyVersionResource::getEloquentQuery()->count())->toBe(0)
            ->and(fn () => AffiliateProgramPolicyVersionResource::assertTenantProgramAccess($programId))
            ->toThrow(HttpException::class)
            ->and($programOptions())->toBe([]);

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

        expect(AffiliateProgramPolicyVersionResource::getEloquentQuery()->pluck('id')->all())->toBe([$versionId])
            ->and(fn () => AffiliateProgramPolicyVersionResource::assertTenantProgramAccess($programId))
            ->not->toThrow(HttpException::class)
            ->and($programOptions())->toHaveKey($programId);

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

        OwnerContext::withOwner($ownerA, function () use ($programId, $programOptions, $versionId): void {
            expect(AffiliateProgramPolicyVersionResource::getEloquentQuery()->pluck('id')->all())->toBe([$versionId])
                ->and(fn () => AffiliateProgramPolicyVersionResource::assertTenantProgramAccess($programId))
                ->not->toThrow(HttpException::class)
                ->and($programOptions())->toHaveKey($programId);
        });

        OwnerContext::withOwner($ownerB, function () use ($programId, $programOptions): void {
            expect(AffiliateProgramPolicyVersionResource::getEloquentQuery()->count())->toBe(0)
                ->and(fn () => AffiliateProgramPolicyVersionResource::assertTenantProgramAccess($programId))
                ->toThrow(HttpException::class)
                ->and($programOptions())->toBe([]);
        });
    } finally {
        Filament::setTenant(null);
        Filament::setCurrentPanel(null);
    }
});
