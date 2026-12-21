<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Pages\FraudReviewPage;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Pages\PayoutBatchPage;
use AIArmada\FilamentAffiliates\Features\Reporting\EntryPoints\Filament\Pages\ReportsPage;

beforeEach(function (): void {
    User::query()->where('email', '!=', 'default-owner@example.com')->delete();
    Permission::query()->delete();
});

it('uses the configured navigation group on affiliate pages', function (): void {
    config(['filament-affiliates.navigation.group' => 'Partners']);

    expect(FraudReviewPage::getNavigationGroup())->toBe('Partners')
        ->and(PayoutBatchPage::getNavigationGroup())->toBe('Partners')
        ->and(ReportsPage::getNavigationGroup())->toBe('Partners');
});

it('FraudReviewPage canAccess requires fraud review abilities', function (): void {
    $user = User::create([
        'name' => 'Fraud Reviewer',
        'email' => 'fraud-reviewer@example.com',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);

    expect(FraudReviewPage::canAccess())->toBeFalse();

    Permission::create(['name' => 'affiliate-fraud-signal.update', 'guard_name' => 'web']);
    $user->givePermissionTo('affiliate-fraud-signal.update');

    expect(FraudReviewPage::canAccess())->toBeTrue();
});

it('FraudReviewPage canAccess allows affiliate.approve ability', function (): void {
    $user = User::create([
        'name' => 'Fraud Approver',
        'email' => 'fraud-approver@example.com',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);

    expect(FraudReviewPage::canAccess())->toBeFalse();

    Permission::create(['name' => 'affiliate.approve', 'guard_name' => 'web']);
    $user->givePermissionTo('affiliate.approve');

    expect(FraudReviewPage::canAccess())->toBeTrue();
});

it('PayoutBatchPage canAccess requires payout abilities', function (): void {
    $user = User::create([
        'name' => 'Payout Operator',
        'email' => 'payout-operator@example.com',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);

    expect(PayoutBatchPage::canAccess())->toBeFalse();

    Permission::create(['name' => 'affiliate-payout.update', 'guard_name' => 'web']);
    $user->givePermissionTo('affiliate-payout.update');

    expect(PayoutBatchPage::canAccess())->toBeTrue();
});

it('PayoutBatchPage canAccess allows affiliate.payout ability', function (): void {
    $user = User::create([
        'name' => 'Affiliate Payout Operator',
        'email' => 'affiliate-payout-operator@example.com',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);

    expect(PayoutBatchPage::canAccess())->toBeFalse();

    Permission::create(['name' => 'affiliate.payout', 'guard_name' => 'web']);
    $user->givePermissionTo('affiliate.payout');

    expect(PayoutBatchPage::canAccess())->toBeTrue();
});

it('ReportsPage canAccess requires analytics ability', function (): void {
    $user = User::create([
        'name' => 'Affiliate Analyst',
        'email' => 'affiliate-analyst@example.com',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);

    expect(ReportsPage::canAccess())->toBeFalse();

    Permission::create(['name' => 'affiliate.viewAnalytics', 'guard_name' => 'web']);
    $user->givePermissionTo('affiliate.viewAnalytics');

    expect(ReportsPage::canAccess())->toBeTrue();
});
