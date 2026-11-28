<?php

declare(strict_types=1);

use AIArmada\Cashier\Support\ActionGuard;
use AIArmada\Cashier\Support\BillingOwnerScope;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\OwnerScopedBillableUser;
use AIArmada\Commerce\Tests\Cashier\Fixtures\PlainOwnerScopedRecord;
use AIArmada\Commerce\Tests\Cashier\Fixtures\Tenant;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;

uses(CashierTestCase::class);

it('treats a plain HasOwner model as owner-scoped by default', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    expect(BillingOwnerScope::modelOwnerConfig(PlainOwnerScopedRecord::class)?->enabled)->toBeTrue()
        ->and(BillingOwnerScope::effectiveOwnerConfig(PlainOwnerScopedRecord::class)?->enabled)->toBeTrue();
});

it('allows single-tenant billing when every owner mode is disabled', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', false);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Single tenant owner']);
    $other = Tenant::query()->create(['name' => 'Single tenant other']);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Single tenant customer',
        'email' => 'single-tenant@example.com',
    ]));

    OwnerContext::withOwner($other, fn () => ActionGuard::assertBillableInScope($billable));

    expect(true)->toBeTrue();
});

it('blocks cross-owner billables when the model-specific scope is enabled', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Scoped owner']);
    $other = Tenant::query()->create(['name' => 'Scoped other']);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Scoped customer',
        'email' => 'scoped-customer@example.com',
    ]));

    expect(fn () => OwnerContext::withOwner($other, fn () => ActionGuard::assertBillableInScope($billable)))
        ->toThrow(AuthorizationException::class);

    OwnerContext::withOwner($owner, fn () => ActionGuard::assertBillableInScope($billable));
});

it('fails closed when a required owner context is missing', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Missing context owner']);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Missing context customer',
        'email' => 'missing-context@example.com',
    ]));

    expect(fn () => ActionGuard::assertBillableInScope($billable))
        ->toThrow(AuthorizationException::class);
});

it('allows global billables only in explicit global context', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $global = OwnerContext::withOwner(null, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Global customer',
        'email' => 'global-customer@example.com',
    ]));

    OwnerContext::withOwner(null, fn () => ActionGuard::assertBillableInScope($global));

    $owner = Tenant::query()->create(['name' => 'Global mutation owner']);

    expect(fn () => OwnerContext::withOwner($owner, fn () => ActionGuard::assertBillableInScope($global)))
        ->toThrow(AuthorizationException::class);
});

it('rejects a billable that is not the configured owner model', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Configured model owner']);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Configured customer',
        'email' => 'configured-customer@example.com',
    ]));

    config()->set('cashier.models.billable', User::class);
    config()->set('commerce-support.owner.enabled', true);

    expect(fn () => OwnerContext::withOwner($owner, fn () => ActionGuard::assertBillableInScope($billable)))
        ->toThrow(AuthorizationException::class);
});

it('fails closed for incomplete owner tuples in explicit global context', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $billable = new OwnerScopedBillableUser;
    $billable->forceFill([
        'id' => 1,
        'name' => 'Incomplete owner',
        'email' => 'incomplete-owner@example.com',
        'owner_type' => Tenant::class,
        'owner_id' => null,
    ]);
    $billable->exists = true;

    expect(fn () => OwnerContext::withOwner(null, fn () => ActionGuard::assertBillableInScope($billable)))
        ->toThrow(AuthorizationException::class);
});

it('fails closed for incomplete owner tuples with an owner context', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Incomplete tuple owner']);

    $billable = new OwnerScopedBillableUser;
    $billable->forceFill([
        'id' => 2,
        'name' => 'Incomplete owner id',
        'email' => 'incomplete-owner-id@example.com',
        'owner_type' => null,
        'owner_id' => $owner->getKey(),
    ]);
    $billable->exists = true;

    expect(fn () => OwnerContext::withOwner($owner, fn () => ActionGuard::assertBillableInScope($billable)))
        ->toThrow(AuthorizationException::class);
});
