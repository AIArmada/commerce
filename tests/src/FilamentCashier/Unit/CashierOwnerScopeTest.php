<?php

declare(strict_types=1);

use AIArmada\Cashier\Policies\SubscriptionPolicy;
use AIArmada\Cashier\Support\OwnerScopedQuery;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\TenantBillableUser;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\TenantRecord;
use AIArmada\Commerce\Tests\Fixtures\Models\User as FixtureUser;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Pages\CreateSubscription;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Schemas\SubscriptionForm;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

if (! function_exists('filamentCashier_invokeProtectedMethod')) {
    function filamentCashier_invokeProtectedMethod(object $object, string $method, array $arguments = []): mixed
    {
        $reflection = new ReflectionMethod($object, $method);

        return $reflection->invokeArgs($object, $arguments);
    }
}

it('scopes user_id queries to current owner billables', function (): void {
    if (! Schema::hasTable('filament_cashier_tenant_billables')) {
        Schema::create('filament_cashier_tenant_billables', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->nullableMorphs('owner');
            $table->timestamps();
        });
    }

    if (! Schema::hasTable('filament_cashier_tenant_records')) {
        Schema::create('filament_cashier_tenant_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('name');
            $table->timestamps();
        });
    }

    /** @var class-string<Model> $ownerModel */
    $ownerModel = config('auth.providers.users.model');

    $ownerA = $ownerModel::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a@example.com',
        'password' => bcrypt('secret'),
    ]);

    $ownerB = $ownerModel::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b@example.com',
        'password' => bcrypt('secret'),
    ]);

    config()->set('cashier.models.billable', TenantBillableUser::class);

    $billableA = OwnerContext::withOwner($ownerA, function () use ($ownerA): TenantBillableUser {
        return TenantBillableUser::query()->create([
            'name' => 'Billable A',
            'email' => 'billable-a@example.com',
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
        ]);
    });

    $billableB = OwnerContext::withOwner($ownerB, function () use ($ownerB): TenantBillableUser {
        return TenantBillableUser::query()->create([
            'name' => 'Billable B',
            'email' => 'billable-b@example.com',
            'owner_type' => $ownerB->getMorphClass(),
            'owner_id' => $ownerB->getKey(),
        ]);
    });

    TenantRecord::query()->create([
        'user_id' => $billableA->getKey(),
        'name' => 'Record A',
    ]);

    TenantRecord::query()->create([
        'user_id' => $billableB->getKey(),
        'name' => 'Record B',
    ]);

    app()->bind(OwnerResolverInterface::class, fn () => new class($ownerA) implements OwnerResolverInterface
    {
        public function __construct(private readonly Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $records = OwnerScopedQuery::apply(TenantRecord::query())
        ->orderBy('name')
        ->pluck('name')
        ->all();

    expect($records)->toBe(['Record A']);
});

it('fails closed when billable supports owner scoping but no owner context exists', function (): void {
    if (! Schema::hasTable('filament_cashier_tenant_billables')) {
        Schema::create('filament_cashier_tenant_billables', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->nullableMorphs('owner');
            $table->timestamps();
        });
    }

    if (! Schema::hasTable('filament_cashier_tenant_records')) {
        Schema::create('filament_cashier_tenant_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('name');
            $table->timestamps();
        });
    }

    /** @var class-string<Model> $ownerModel */
    $ownerModel = config('auth.providers.users.model');

    $ownerA = $ownerModel::query()->create([
        'name' => 'Owner A3',
        'email' => 'owner-a3@example.com',
        'password' => bcrypt('secret'),
    ]);

    config()->set('cashier.models.billable', TenantBillableUser::class);

    $billableA = OwnerContext::withOwner($ownerA, function () use ($ownerA): TenantBillableUser {
        return TenantBillableUser::query()->create([
            'name' => 'Billable A3',
            'email' => 'billable-a3@example.com',
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
        ]);
    });

    TenantRecord::query()->create([
        'user_id' => $billableA->getKey(),
        'name' => 'Record A3',
    ]);

    // No OwnerResolver binding here: OwnerContext::resolve() returns null.
    // Since the billable model supports owner scoping, this must fail closed.
    $records = OwnerScopedQuery::apply(TenantRecord::query())
        ->pluck('name')
        ->all();

    expect($records)->toBe([]);
});

it('fails closed without throwing for owner-scoped models when no owner context exists', function (): void {
    if (! Schema::hasTable('filament_cashier_tenant_billables')) {
        Schema::create('filament_cashier_tenant_billables', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->nullableMorphs('owner');
            $table->timestamps();
        });
    }

    /** @var class-string<Model> $ownerModel */
    $ownerModel = config('auth.providers.users.model');

    $owner = $ownerModel::query()->create([
        'name' => 'Owner Scoped Check',
        'email' => 'owner-scoped-check@example.com',
        'password' => bcrypt('secret'),
    ]);

    config()->set('cashier.models.billable', TenantBillableUser::class);

    OwnerContext::withOwner($owner, function () use ($owner): void {
        TenantBillableUser::query()->create([
            'name' => 'Billable Scoped',
            'email' => 'billable-scoped@example.com',
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
        ]);
    });

    app()->bind(OwnerResolverInterface::class, fn () => new class implements OwnerResolverInterface
    {
        public function resolve(): ?RecordReference
        {
            return null;
        }
    });

    $count = OwnerScopedQuery::apply(TenantBillableUser::query())->count();

    expect($count)->toBe(0);
});

it('fails closed for owner-scoped target models even when billable model is not owner-scoped', function (): void {
    if (! Schema::hasTable('filament_cashier_tenant_billables')) {
        Schema::create('filament_cashier_tenant_billables', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->nullableMorphs('owner');
            $table->timestamps();
        });
    }

    /** @var class-string<Model> $ownerModel */
    $ownerModel = config('auth.providers.users.model');

    $owner = $ownerModel::query()->create([
        'name' => 'Owner Scoped Fallback',
        'email' => 'owner-scoped-fallback@example.com',
        'password' => bcrypt('secret'),
    ]);

    OwnerContext::withOwner($owner, function () use ($owner): void {
        TenantBillableUser::query()->create([
            'name' => 'Scoped Model Record',
            'email' => 'scoped-model-record@example.com',
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
        ]);
    });

    config()->set('cashier.models.billable', FixtureUser::class);

    app()->bind(OwnerResolverInterface::class, fn () => new class implements OwnerResolverInterface
    {
        public function resolve(): ?RecordReference
        {
            return null;
        }
    });

    $count = OwnerScopedQuery::apply(TenantBillableUser::query())->count();

    expect($count)->toBe(0);
});

it('blocks selecting a cross-tenant customer when an owner context exists', function (): void {
    if (! Schema::hasTable('filament_cashier_tenant_billables')) {
        Schema::create('filament_cashier_tenant_billables', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->nullableMorphs('owner');
            $table->timestamps();
        });
    }

    /** @var class-string<Model> $ownerModel */
    $ownerModel = config('auth.providers.users.model');

    $ownerA = $ownerModel::query()->create([
        'name' => 'Owner A2',
        'email' => 'owner-a2@example.com',
        'password' => bcrypt('secret'),
    ]);

    $ownerB = $ownerModel::query()->create([
        'name' => 'Owner B2',
        'email' => 'owner-b2@example.com',
        'password' => bcrypt('secret'),
    ]);

    config()->set('cashier.models.billable', TenantBillableUser::class);

    $billableA = OwnerContext::withOwner($ownerA, function () use ($ownerA): TenantBillableUser {
        return TenantBillableUser::query()->create([
            'name' => 'Billable A2',
            'email' => 'billable-a2@example.com',
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
        ]);
    });

    $billableB = OwnerContext::withOwner($ownerB, function () use ($ownerB): TenantBillableUser {
        return TenantBillableUser::query()->create([
            'name' => 'Billable B2',
            'email' => 'billable-b2@example.com',
            'owner_type' => $ownerB->getMorphClass(),
            'owner_id' => $ownerB->getKey(),
        ]);
    });

    app()->bind(OwnerResolverInterface::class, fn () => new class($ownerA) implements OwnerResolverInterface
    {
        public function __construct(private readonly Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    Auth::guard()->setUser($ownerA);

    app()->instance(SubscriptionPolicy::class, new class extends SubscriptionPolicy
    {
        public function viewBillable(Model $user, Model $billable): bool
        {
            return true;
        }
    });

    $page = app(CreateSubscription::class);

    expect(fn () => filamentCashier_invokeProtectedMethod($page, 'handleRecordCreation', [[
        'billable_id' => $billableB->getKey(),
        'gateway' => 'chip',
        'type' => 'default',
        'plan_id' => 'plan_a',
        'quantity' => 1,
        'has_trial' => false,
        'trial_days' => 14,
        'payment_method' => null,
    ]]))->toThrow(AuthorizationException::class);

    expect(SubscriptionForm::getCustomerOptions())
        ->toBeArray()
        ->toHaveKey((string) $billableA->getKey())
        ->not->toHaveKey((string) $billableB->getKey());
});
