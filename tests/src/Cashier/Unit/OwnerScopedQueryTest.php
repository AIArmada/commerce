<?php

declare(strict_types=1);

use AIArmada\Cashier\Support\OwnerScopedQuery;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription as ChipSubscription;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\CustomTupleRecord;
use AIArmada\Commerce\Tests\Cashier\Fixtures\OwnerKeySubscription;
use AIArmada\Commerce\Tests\Cashier\Fixtures\OwnerScopedBillableUser;
use AIArmada\Commerce\Tests\Cashier\Fixtures\PlainOwnerScopedRecord;
use AIArmada\Commerce\Tests\Cashier\Fixtures\ShadowSubscription;
use AIArmada\Commerce\Tests\Cashier\Fixtures\Tenant;
use AIArmada\Commerce\Tests\Cashier\Fixtures\UnscopedRecord;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Cashier\Cashier as StripeCashier;
use Laravel\Cashier\Subscription as StripeSubscription;

uses(CashierTestCase::class);

function createOwnerScopeTables(): void
{
    if (! Schema::hasTable('plain_owner_scoped_records')) {
        Schema::create('plain_owner_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->nullableMorphs('owner');
            $table->timestamps();
        });
    }

    if (! Schema::hasTable('custom_tuple_records')) {
        Schema::create('custom_tuple_records', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('tenant_type')->nullable();
            $table->string('tenant_id')->nullable();
            $table->timestamps();
        });
    }

    if (! Schema::hasTable('unscoped_records')) {
        Schema::create('unscoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
    }
}

it('keeps reads functional when every owner mode is disabled', function (): void {
    createOwnerScopeTables();

    config()->set('commerce-support.owner.enabled', false);
    config()->set('cashier.models.billable', null);

    UnscopedRecord::query()->create(['name' => 'single-tenant-a']);
    UnscopedRecord::query()->create(['name' => 'single-tenant-b']);

    $names = OwnerScopedQuery::apply(UnscopedRecord::query())
        ->orderBy('name')
        ->pluck('name')
        ->all();

    expect($names)->toBe(['single-tenant-a', 'single-tenant-b']);
});

it('enables the default owner tuple for a plain HasOwner model', function (): void {
    createOwnerScopeTables();

    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Plain owner']);

    OwnerContext::withOwner($owner, fn () => PlainOwnerScopedRecord::query()->create(['name' => 'owned']));
    OwnerContext::withOwner(null, fn () => PlainOwnerScopedRecord::query()->create(['name' => 'global']));

    $owned = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(PlainOwnerScopedRecord::query())->pluck('name')->all());
    $global = OwnerContext::withOwner(null, fn () => OwnerScopedQuery::apply(PlainOwnerScopedRecord::query())->pluck('name')->all());

    expect($owned)->toBe(['owned'])
        ->and($global)->toBe(['global']);
});

it('preserves custom owner tuple columns', function (): void {
    createOwnerScopeTables();

    $owner = Tenant::query()->create(['name' => 'Custom tuple owner']);

    OwnerContext::withOwner($owner, fn () => CustomTupleRecord::query()->create(['name' => 'custom-owned']));
    OwnerContext::withOwner(null, fn () => CustomTupleRecord::query()->create(['name' => 'custom-global']));

    $owned = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(CustomTupleRecord::query())->pluck('name')->all());
    $global = OwnerContext::withOwner(null, fn () => OwnerScopedQuery::apply(CustomTupleRecord::query())->pluck('name')->all());

    expect($owned)->toBe(['custom-owned'])
        ->and($global)->toBe(['custom-global']);
});

it('fails closed when owner mode is enabled but no billable mapping exists', function (): void {
    createOwnerScopeTables();

    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);

    $owner = Tenant::query()->create(['name' => 'Mapping owner']);

    UnscopedRecord::query()->create(['name' => 'unprovable']);

    $count = OwnerContext::withOwner(
        $owner,
        fn () => OwnerScopedQuery::apply(UnscopedRecord::query())->count(),
    );

    expect($count)->toBe(0);
});

it('fails closed when global owner mode has no billable owner tuple', function (): void {
    createOwnerScopeTables();

    config()->set('commerce-support.owner.enabled', true);
    config()->set('cashier.models.billable', User::class);
    config()->set('cashier.tests.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Global mapping owner']);

    UnscopedRecord::query()->create(['name' => 'global-unprovable']);

    $count = OwnerContext::withOwner(
        $owner,
        fn () => OwnerScopedQuery::apply(UnscopedRecord::query())->count(),
    );

    expect($count)->toBe(0);
});

it('scopes Stripe subscriptions through the billable relation even without target owner columns', function (): void {
    $owner = Tenant::query()->create(['name' => 'Stripe owner']);
    $other = Tenant::query()->create(['name' => 'Stripe other']);

    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Stripe customer',
        'email' => 'stripe-owner@example.com',
    ]));

    $foreignKey = $billable->getForeignKey();

    if (! Schema::hasTable('subscriptions')) {
        Schema::create('subscriptions', function (Blueprint $table) use ($foreignKey): void {
            $table->id();
            $table->unsignedBigInteger($foreignKey);
            $table->string('type');
            $table->string('stripe_id')->unique();
            $table->string('stripe_status');
            $table->string('stripe_price')->nullable();
            $table->integer('quantity')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });
    }

    $originalCustomerModel = StripeCashier::$customerModel;
    StripeCashier::useCustomerModel(OwnerScopedBillableUser::class);

    try {
        StripeSubscription::query()->create([
            $foreignKey => $billable->getKey(),
            'type' => 'default',
            'stripe_id' => 'sub_stripe_owner',
            'stripe_status' => 'active',
        ]);

        $owned = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(StripeSubscription::query())->count());
        $crossTenant = OwnerContext::withOwner($other, fn () => OwnerScopedQuery::apply(StripeSubscription::query())->count());

        expect($owned)->toBe(1)
            ->and($crossTenant)->toBe(0);
    } finally {
        StripeCashier::useCustomerModel($originalCustomerModel);
    }
});

it('scopes CHIP subscriptions through the billable morph when native owner mode is off', function (): void {
    $owner = Tenant::query()->create(['name' => 'CHIP owner']);
    $other = Tenant::query()->create(['name' => 'CHIP other']);

    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('cashier-chip.features.owner.enabled', false);
    config()->set('commerce-support.owner.enabled', false);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'CHIP customer',
        'email' => 'chip-owner@example.com',
    ]));

    if (! Schema::hasTable('cashier_chip_subscriptions')) {
        Schema::create('cashier_chip_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('billable_type');
            $table->string('billable_id');
            $table->string('owner_type')->nullable();
            $table->string('owner_id')->nullable();
            $table->string('type');
            $table->string('chip_id')->unique();
            $table->string('chip_status');
            $table->string('chip_price')->nullable();
            $table->integer('quantity')->nullable();
            $table->string('billing_interval')->default('month');
            $table->integer('billing_interval_count')->default(1);
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('next_billing_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });
    }

    $originalSubscriptionModel = CashierChip::$subscriptionModel;
    CashierChip::useSubscriptionModel(ChipSubscription::class);

    try {
        ChipSubscription::query()->create([
            'billable_type' => $billable->getMorphClass(),
            'billable_id' => (string) $billable->getKey(),
            'type' => 'default',
            'chip_id' => 'chip-subscription-native-off',
            'chip_status' => SubscriptionStatus::Active,
            'chip_price' => 'price_basic_monthly',
            'quantity' => 1,
        ]);

        $owned = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(ChipSubscription::query())->count());
        $crossTenant = OwnerContext::withOwner($other, fn () => OwnerScopedQuery::apply(ChipSubscription::query())->count());

        expect($owned)->toBe(1)
            ->and($crossTenant)->toBe(0);
    } finally {
        CashierChip::useSubscriptionModel($originalSubscriptionModel);
    }
});

it('does not duplicate rows when the same owner constraint is added twice', function (): void {
    createOwnerScopeTables();

    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Double constraint owner']);

    OwnerContext::withOwner($owner, fn () => PlainOwnerScopedRecord::query()->create(['name' => 'single']));

    $records = OwnerContext::withOwner($owner, function (): array {
        $query = OwnerScopedQuery::apply(PlainOwnerScopedRecord::query());
        $query = OwnerScopedQuery::apply($query);

        return $query->pluck('name')->all();
    });

    expect($records)->toBe(['single']);
});

it('uses the relation owner key for billable subqueries', function (): void {
    $owner = Tenant::query()->create(['name' => 'Owner key tenant']);
    $other = Tenant::query()->create(['name' => 'Owner key other']);

    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    if (! Schema::hasTable('owner_key_subscriptions')) {
        Schema::create('owner_key_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->string('billable_email');
            $table->timestamps();
        });
    }

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Owner Key Customer',
        'email' => 'owner-key@example.com',
    ]));

    OwnerKeySubscription::query()->create(['billable_email' => $billable->getAttribute('email')]);

    $owned = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(OwnerKeySubscription::query())->count());
    $crossTenant = OwnerContext::withOwner($other, fn () => OwnerScopedQuery::apply(OwnerKeySubscription::query())->count());

    expect($owned)->toBe(1)
        ->and($crossTenant)->toBe(0);
});

it('qualifies owner tuple columns when the query joins a table with the same columns', function (): void {
    createOwnerScopeTables();

    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Qualified owner']);

    OwnerContext::withOwner($owner, fn () => PlainOwnerScopedRecord::query()->create(['name' => 'qualified']));

    $count = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(
        PlainOwnerScopedRecord::query()->join('plain_owner_scoped_records as shadow', 'shadow.id', '=', 'plain_owner_scoped_records.id'),
    )->count());

    expect($count)->toBe(1);
});

it('scopes the configured Stripe customer model through a safe same-table mapping', function (): void {
    $owner = Tenant::query()->create(['name' => 'Mapped Stripe owner']);
    $other = Tenant::query()->create(['name' => 'Mapped Stripe other']);

    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Mapped Stripe customer',
        'email' => 'mapped-stripe@example.com',
        'stripe_id' => 'cus_mapped_stripe',
    ]));

    if (! Schema::hasTable('subscriptions')) {
        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('type');
            $table->string('stripe_id')->unique();
            $table->string('stripe_status');
            $table->string('stripe_price')->nullable();
            $table->integer('quantity')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });
    }

    $originalCustomerModel = StripeCashier::$customerModel;
    StripeCashier::useCustomerModel(User::class);

    try {
        StripeSubscription::query()->create([
            'user_id' => $billable->getKey(),
            'type' => 'default',
            'stripe_id' => 'sub_mapped_stripe',
            'stripe_status' => 'active',
        ]);

        $owned = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(StripeSubscription::query())->count());
        $crossTenant = OwnerContext::withOwner($other, fn () => OwnerScopedQuery::apply(StripeSubscription::query())->count());

        expect($owned)->toBe(1)
            ->and($crossTenant)->toBe(0);
    } finally {
        StripeCashier::useCustomerModel($originalCustomerModel);
    }
});

it('fails closed for same-table classes that are not the mapped Stripe customer model', function (): void {
    $owner = Tenant::query()->create(['name' => 'Shadow owner']);

    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Shadow customer',
        'email' => 'shadow@example.com',
    ]));

    if (! Schema::hasTable('shadow_subscriptions')) {
        Schema::create('shadow_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
    }

    $originalCustomerModel = StripeCashier::$customerModel;
    StripeCashier::useCustomerModel(User::class);

    try {
        ShadowSubscription::query()->create(['user_id' => $billable->getKey()]);

        $count = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(ShadowSubscription::query())->count());

        expect($count)->toBe(0);
    } finally {
        StripeCashier::useCustomerModel($originalCustomerModel);
    }
});

it('applies both native and billable ownership when both scopes are enforced', function (): void {
    $owner = Tenant::query()->create(['name' => 'Dual scope owner']);
    $other = Tenant::query()->create(['name' => 'Dual scope other']);

    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('cashier-chip.features.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $ownerBillable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Dual owner customer',
        'email' => 'dual-owner@example.com',
    ]));

    $otherBillable = OwnerContext::withOwner($other, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Dual other customer',
        'email' => 'dual-other@example.com',
    ]));

    if (! Schema::hasTable('cashier_chip_subscriptions')) {
        Schema::create('cashier_chip_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('billable_type');
            $table->string('billable_id');
            $table->string('owner_type')->nullable();
            $table->string('owner_id')->nullable();
            $table->string('type');
            $table->string('chip_id')->unique();
            $table->string('chip_status');
            $table->string('chip_price')->nullable();
            $table->integer('quantity')->nullable();
            $table->string('billing_interval')->default('month');
            $table->integer('billing_interval_count')->default(1);
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('next_billing_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });
    }

    $subscriptionId = (string) Str::uuid();
    $mismatchedId = (string) Str::uuid();

    DB::table('cashier_chip_subscriptions')->insert([
        [
            'id' => $subscriptionId,
            'billable_type' => $ownerBillable->getMorphClass(),
            'billable_id' => (string) $ownerBillable->getKey(),
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
            'type' => 'default',
            'chip_id' => 'chip-dual-owner',
            'chip_status' => 'active',
            'chip_price' => 'price_basic_monthly',
            'quantity' => 1,
            'billing_interval' => 'month',
            'billing_interval_count' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'id' => $mismatchedId,
            'billable_type' => $otherBillable->getMorphClass(),
            'billable_id' => (string) $otherBillable->getKey(),
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
            'type' => 'default',
            'chip_id' => 'chip-dual-mismatched',
            'chip_status' => 'active',
            'chip_price' => 'price_basic_monthly',
            'quantity' => 1,
            'billing_interval' => 'month',
            'billing_interval_count' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $originalSubscriptionModel = CashierChip::$subscriptionModel;
    CashierChip::useSubscriptionModel(ChipSubscription::class);

    try {
        $matching = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(ChipSubscription::query())->count());
        $mismatched = OwnerContext::withOwner($other, fn () => OwnerScopedQuery::apply(ChipSubscription::query())->count());

        expect($matching)->toBe(1)
            ->and($mismatched)->toBe(0);
    } finally {
        CashierChip::useSubscriptionModel($originalSubscriptionModel);
    }
});

it('preserves the default global exclusion and honors explicit include-global', function (): void {
    createOwnerScopeTables();

    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Include global owner']);

    OwnerContext::withOwner($owner, fn () => PlainOwnerScopedRecord::query()->create(['name' => 'owned']));
    OwnerContext::withOwner(null, fn () => PlainOwnerScopedRecord::query()->create(['name' => 'global']));

    $default = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(PlainOwnerScopedRecord::query())->pluck('name')->all());
    $withGlobal = OwnerContext::withOwner($owner, fn () => OwnerScopedQuery::apply(PlainOwnerScopedRecord::query(), null, true)->orderBy('name')->pluck('name')->all());

    expect($default)->toBe(['owned'])
        ->and($withGlobal)->toBe(['global', 'owned']);
});
