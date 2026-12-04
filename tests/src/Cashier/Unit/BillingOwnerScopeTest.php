<?php

declare(strict_types=1);

use AIArmada\Cashier\Drivers\StripeGateway;
use AIArmada\Cashier\Support\ActionGuard;
use AIArmada\Cashier\Support\BillingOwnerScope;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\CustomTupleRecord;
use AIArmada\Commerce\Tests\Cashier\Fixtures\OwnerScopedBillableUser;
use AIArmada\Commerce\Tests\Cashier\Fixtures\PlainOwnerScopedRecord;
use AIArmada\Commerce\Tests\Cashier\Fixtures\Tenant;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

uses(CashierTestCase::class);

it('inherits the global setting for a plain HasOwner model', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    expect(BillingOwnerScope::modelOwnerConfig(PlainOwnerScopedRecord::class)?->enabled)->toBeFalse()
        ->and(BillingOwnerScope::effectiveOwnerConfig(PlainOwnerScopedRecord::class))->toBeNull();

    config()->set('commerce-support.owner.enabled', true);

    expect(BillingOwnerScope::modelOwnerConfig(PlainOwnerScopedRecord::class)?->enabled)->toBeTrue()
        ->and(BillingOwnerScope::effectiveOwnerConfig(PlainOwnerScopedRecord::class)?->enabled)->toBeTrue();
});

it('preserves a disabled package override against global billing mode', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', false);
    config()->set('commerce-support.owner.enabled', true);

    expect(BillingOwnerScope::ownerModeEnabled())->toBeFalse()
        ->and(BillingOwnerScope::billableOwnerConfig())->toBeNull()
        ->and(BillingOwnerScope::effectiveOwnerConfig(OwnerScopedBillableUser::class))->toBeNull();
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

    expect(fn () => OwnerContext::withOwner($other, fn () => ActionGuard::assertBillableInScope($billable)))
        ->not->toThrow(Throwable::class);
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

it('rejects unsaved billable identities in owner and global contexts', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Unsaved owner']);

    $billable = new OwnerScopedBillableUser;
    $billable->forceFill([
        'id' => 9001,
        'name' => 'Unsaved customer',
        'email' => 'unsaved@example.com',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);

    expect(BillingOwnerScope::billableMatchesOwner($billable, $owner))->toBeFalse()
        ->and(fn () => OwnerContext::withOwner($owner, fn () => ActionGuard::assertBillableInScope($billable)))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner(null, fn () => ActionGuard::assertBillableInScope($billable)))
        ->toThrow(AuthorizationException::class);
});

it('matches persisted custom owner tuple columns', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Custom tuple match owner']);
    $other = Tenant::query()->create(['name' => 'Custom tuple match other']);

    if (! Schema::hasTable('custom_tuple_records')) {
        Schema::create('custom_tuple_records', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('tenant_type')->nullable();
            $table->string('tenant_id')->nullable();
            $table->timestamps();
        });
    }

    $record = OwnerContext::withOwner($owner, fn () => CustomTupleRecord::query()->create(['name' => 'custom-match']));

    $global = OwnerContext::withOwner(null, fn () => CustomTupleRecord::query()->create(['name' => 'custom-global']));

    expect(BillingOwnerScope::billableMatchesOwner($record, $owner))->toBeTrue()
        ->and(BillingOwnerScope::billableMatchesOwner($record, $other))->toBeFalse()
        ->and(BillingOwnerScope::billableMatchesOwner($global, null))->toBeTrue()
        ->and(BillingOwnerScope::billableMatchesOwner($global, $owner))->toBeFalse();
});

it('allows a persisted owner-as-subject identity only for models without an owner tuple', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    $subject = User::query()->create([
        'name' => 'Owner subject',
        'email' => 'owner-subject@example.com',
    ]);

    $other = User::query()->create([
        'name' => 'Other subject',
        'email' => 'other-subject@example.com',
    ]);

    expect(BillingOwnerScope::billableMatchesOwner($subject, $subject))->toBeTrue()
        ->and(BillingOwnerScope::billableMatchesOwner($subject, $other))->toBeFalse()
        ->and(BillingOwnerScope::billableMatchesOwner($subject, null))->toBeFalse();
});

it('prefers the native scope of an explicitly overridden billable model', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    expect(BillingOwnerScope::billableOwnerConfig()?->ownerTypeColumn)->toBe('owner_type')
        ->and(BillingOwnerScope::billableOwnerConfig(CustomTupleRecord::class)?->ownerTypeColumn)->toBe('tenant_type')
        ->and(BillingOwnerScope::billableOwnerConfig(CustomTupleRecord::class)?->ownerIdColumn)->toBe('tenant_id')
        ->and(BillingOwnerScope::billableOwnerConfig(User::class)?->ownerTypeColumn)->toBe('owner_type')
        ->and(BillingOwnerScope::ownerModeEnabled(CustomTupleRecord::class))->toBeTrue();
});

it('does not let an unsaved gateway model override disable an enforced billable boundary', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    expect(BillingOwnerScope::ownerModeEnabled(User::class))->toBeTrue()
        ->and(BillingOwnerScope::billableOwnerConfig(User::class)?->enabled)->toBeTrue();
});

it('scopes gateway lookup through the configured tuple when the gateway model override has none', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Override owner']);
    $other = Tenant::query()->create(['name' => 'Override other']);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Override customer',
        'email' => 'override-customer@example.com',
        'stripe_id' => 'cus_override_owner',
    ]));

    $gateway = new StripeGateway(['model' => User::class]);

    $resolved = OwnerContext::withOwner($owner, fn () => $gateway->findBillable('cus_override_owner'));
    $crossTenant = OwnerContext::withOwner($other, fn () => $gateway->findBillable('cus_override_owner'));
    $missingContext = $gateway->findBillable('cus_override_owner');

    expect($resolved)->not->toBeNull()
        ->and($resolved?->getKey())->toBe($billable->getKey())
        ->and($crossTenant)->toBeNull()
        ->and($missingContext)->toBeNull();
});

it('resolves only global billables in explicit global context', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Explicit global owner']);

    $global = OwnerContext::withOwner(null, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Explicit global customer',
        'email' => 'explicit-global@example.com',
        'stripe_id' => 'cus_explicit_global',
    ]));

    OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Tenant customer',
        'email' => 'explicit-tenant@example.com',
        'stripe_id' => 'cus_explicit_tenant',
    ]));

    $gateway = new StripeGateway;

    $explicitGlobal = OwnerContext::withOwner(null, fn () => $gateway->findBillable('cus_explicit_global'));
    $tenantInGlobal = OwnerContext::withOwner(null, fn () => $gateway->findBillable('cus_explicit_tenant'));
    $globalInTenant = OwnerContext::withOwner($owner, fn () => $gateway->findBillable('cus_explicit_global'));

    expect($explicitGlobal?->getKey())->toBe($global->getKey())
        ->and($tenantInGlobal)->toBeNull()
        ->and($globalInTenant)->toBeNull();
});

it('applies a billable model’s native scope when the default billing model is unscoped', function (): void {
    config()->set('cashier.models.billable', User::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Native scope owner']);
    $other = Tenant::query()->create(['name' => 'Other native scope owner']);
    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Native scope customer',
        'email' => 'native-scope@example.com',
    ]));

    OwnerContext::withOwner($owner, fn () => ActionGuard::assertBillableInScope($billable));

    expect(fn () => OwnerContext::withOwner($other, fn () => ActionGuard::assertBillableInScope($billable)))
        ->toThrow(AuthorizationException::class);
});

it('checks the stored owner values when a billable has unsaved changes', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Stored tuple owner']);
    $other = Tenant::query()->create(['name' => 'Other stored tuple owner']);
    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Stored tuple customer',
        'email' => 'stored-tuple@example.com',
    ]));

    $billable->owner_id = $other->getKey();

    expect(BillingOwnerScope::billableMatchesOwner($billable, $owner))->toBeTrue()
        ->and(BillingOwnerScope::billableMatchesOwner($billable, $other))->toBeFalse();
});
