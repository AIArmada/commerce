<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource\Pages\ListAffiliateCustomerAssignments;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource\Pages\ListAffiliateReconciliationDiscrepancies;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource\Pages\ListAffiliateProgramPolicyVersions;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('denies commercial integrity mutations to read-only affiliates operators', function (): void {
    $this->actingAs(User::factory()->create());
    Gate::define('affiliate-program-policy-version.viewAny', fn (): bool => true);
    Gate::define('affiliate-customer-assignment.update', fn (): bool => false);
    Gate::define('affiliate-reconciliation-discrepancy.update', fn (): bool => false);
    Gate::define('affiliate-program-policy-version.update', fn (): bool => false);
    Gate::define('affiliate-program-policy-version.create', fn (): bool => false);

    $assignment = new AffiliateCustomerAssignment(['status' => 'active']);
    $discrepancy = new AffiliateReconciliationDiscrepancy(['status' => 'open']);
    $policy = new AffiliateProgramPolicyVersion(['status' => 'draft']);
    $terminate = AffiliateCustomerAssignmentResource::table(Table::make(new ListAffiliateCustomerAssignments))->getAction('terminate');
    $resolve = AffiliateReconciliationDiscrepancyResource::table(Table::make(new ListAffiliateReconciliationDiscrepancies))->getAction('resolve');
    $activate = AffiliateProgramPolicyVersionResource::table(Table::make(new ListAffiliateProgramPolicyVersions))->getAction('activate');
    [$draft] = (new ReflectionMethod(ListAffiliateProgramPolicyVersions::class, 'getHeaderActions'))->invoke(new ListAffiliateProgramPolicyVersions);

    expect(AffiliateProgramPolicyVersionResource::canViewAny())->toBeTrue()
        ->and($terminate->isAuthorized())->toBeFalse()
        ->and($resolve->isAuthorized())->toBeFalse()
        ->and($activate->isAuthorized())->toBeFalse()
        ->and($draft->isAuthorized())->toBeFalse()
        ->and(fn () => $terminate->call(['record' => $assignment, 'data' => ['reason' => 'unauthorized']]))->toThrow(HttpException::class)
        ->and(fn () => $resolve->call(['record' => $discrepancy]))->toThrow(HttpException::class)
        ->and(fn () => $activate->call(['record' => $policy]))->toThrow(HttpException::class)
        ->and(fn () => $draft->call(['data' => []]))->toThrow(HttpException::class);

    Gate::define('affiliate-customer-assignment.update', fn (): bool => true);
    Gate::define('affiliate-reconciliation-discrepancy.update', fn (): bool => true);
    Gate::define('affiliate-program-policy-version.update', fn (): bool => true);
    Gate::define('affiliate-program-policy-version.create', fn (): bool => true);

    expect($terminate->isAuthorized())->toBeTrue()
        ->and($resolve->isAuthorized())->toBeTrue()
        ->and($activate->isAuthorized())->toBeTrue()
        ->and($draft->isAuthorized())->toBeTrue();
});

it('parses a policy draft date submitted as a Filament string', function (): void {
    $this->actingAs(User::factory()->create());
    Gate::define('affiliate-program-policy-version.create', fn (): bool => true);

    $admin = Mockery::mock(ProgramPolicyAdministration::class);
    $admin->shouldReceive('createDraft')->once()->with('program-reference', Mockery::on(fn (array $terms): bool => $terms['effective_from'] === '2027-01-02T03:04:05+00:00' && $terms['commission_value'] === 1000))->andReturn('draft-reference');
    app()->instance(ProgramPolicyAdministration::class, $admin);
    [$draft] = (new ReflectionMethod(ListAffiliateProgramPolicyVersions::class, 'getHeaderActions'))->invoke(new ListAffiliateProgramPolicyVersions);

    $draft->call(['data' => [
        'program_id' => 'program-reference',
        'commission_type' => 'percentage',
        'commission_value' => '1000',
        'qualification_event' => null,
        'effective_from' => '2027-01-02T03:04:05Z',
    ]]);
});
