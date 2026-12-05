<?php

declare(strict_types=1);

use AIArmada\Cashier\Actions\ChangeCustomerSubscription;
use AIArmada\Cashier\CashierServiceProvider;
use AIArmada\Cashier\Events\SubscriptionCanceled;
use AIArmada\Cashier\Policies\SubscriptionPolicy;
use AIArmada\Cashier\Queries\FindOwnerSubscription;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\CashierChip\CashierChipServiceProvider;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription as ChipSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem as ChipSubscriptionItem;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\ChipBillableUser;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\TenantRecord;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Pages\ViewSubscription;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    app()->register(CashierServiceProvider::class);
    app()->register(CashierChipServiceProvider::class);

    config()->set('cashier.models.billable', ChipBillableUser::class);
    config()->set('cashier.gateways', [
        'chip' => [
            'driver' => 'chip',
            'label' => 'CHIP',
            'icon' => 'heroicon-o-cube',
            'color' => 'emerald',
            'dashboard_url' => 'https://gate.chip-in.asia',
        ],
    ]);

    if (! Schema::hasTable('cashier_chip_subscriptions')) {
        Schema::create('cashier_chip_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('billable');
            $table->nullableUuidMorphs('owner');
            $table->string('type');
            $table->string('chip_id')->unique();
            $table->string('chip_status');
            $table->string('chip_price')->nullable();
            $table->integer('quantity')->nullable();
            $table->string('recurring_token')->nullable();
            $table->string('billing_interval')->default('month');
            $table->integer('billing_interval_count')->default(1);
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('next_billing_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });
    }

    if (! Schema::hasTable('cashier_chip_subscription_items')) {
        Schema::create('cashier_chip_subscription_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('subscription_id');
            $table->nullableUuidMorphs('owner');
            $table->string('chip_id')->unique();
            $table->string('chip_product')->nullable();
            $table->string('chip_price')->nullable();
            $table->integer('quantity')->nullable();
            $table->integer('unit_amount')->nullable();
            $table->timestamps();
        });
    }

    if (! Schema::hasTable('filament_cashier_tenant_records')) {
        Schema::create('filament_cashier_tenant_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id');
            $table->string('name');
            $table->timestamps();
        });
    }
});

/**
 * @return array{admin: ChipBillableUser, customer: ChipBillableUser, owner: TenantRecord, subscription: ChipSubscription}
 */
function adminOwnerSubscriptionFixture(): array
{
    $admin = ChipBillableUser::query()->create([
        'name' => 'Billing Admin',
        'email' => 'billing-admin@example.com',
        'password' => bcrypt('secret'),
    ]);

    $customer = ChipBillableUser::query()->create([
        'name' => 'Billing Customer',
        'email' => 'billing-customer@example.com',
        'password' => bcrypt('secret'),
    ]);

    $owner = TenantRecord::query()->create([
        'user_id' => $admin->getKey(),
        'name' => 'Billing Team',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    Auth::guard()->setUser($admin);

    CashierChip::useCustomerModel(ChipBillableUser::class);
    CashierChip::useSubscriptionModel(ChipSubscription::class);
    CashierChip::useSubscriptionItemModel(ChipSubscriptionItem::class);

    $admin->linkChipCustomerToOwner($owner);
    $customer->linkChipCustomerToOwner($owner);

    $id = (string) Str::uuid();
    $subscription = ChipSubscription::query()->create([
        'id' => $id,
        'billable_type' => $customer->getMorphClass(),
        'billable_id' => (string) $customer->getKey(),
        'type' => 'default',
        'chip_id' => 'sub_' . $id,
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_basic_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'trial_ends_at' => null,
        'next_billing_at' => Carbon::now()->addMonth(),
        'ends_at' => null,
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]);

    return compact('admin', 'customer', 'owner', 'subscription');
}

function permissiveSubscriptionPolicy(): SubscriptionPolicy
{
    return new class extends SubscriptionPolicy
    {
        public function view(Model $user, Model $subscription): bool
        {
            return true;
        }

        public function cancel(Model $user, Model $subscription): bool
        {
            return true;
        }

        public function resume(Model $user, Model $subscription): bool
        {
            return true;
        }
    };
}

it('resolves subscriptions for a different billable inside the owner scope', function (): void {
    $fixture = adminOwnerSubscriptionFixture();

    $subscription = app(FindOwnerSubscription::class)->handle('chip', (string) $fixture['subscription']->getKey());

    expect($subscription)->not->toBeNull()
        ->and($subscription?->userId)->toBe((string) $fixture['customer']->getKey());

    app()->instance(SubscriptionPolicy::class, permissiveSubscriptionPolicy());

    $page = app(ViewSubscription::class);
    $page->mount('chip-' . $fixture['subscription']->getKey());

    expect($page->getSubheading())->toBe('price_basic_monthly');
});

it('keeps owner-wide lookups inside the current owner scope even for privileged policies', function (): void {
    $fixture = adminOwnerSubscriptionFixture();

    app()->instance(SubscriptionPolicy::class, permissiveSubscriptionPolicy());

    $otherOwner = TenantRecord::query()->create([
        'user_id' => $fixture['admin']->getKey(),
        'name' => 'Other Billing Team',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($otherOwner));

    expect(app(FindOwnerSubscription::class)->handle('chip', (string) $fixture['subscription']->getKey()))->toBeNull()
        ->and(fn () => app(ChangeCustomerSubscription::class)->cancelForOwner(
            $fixture['admin'],
            'chip',
            (string) $fixture['subscription']->getKey(),
        ))->toThrow(AuthorizationException::class);
});

it('validates a full bulk selection before canceling any subscription', function (): void {
    $fixture = adminOwnerSubscriptionFixture();

    app()->instance(SubscriptionPolicy::class, permissiveSubscriptionPolicy());
    Event::fake([SubscriptionCanceled::class]);

    $other = ChipSubscription::query()->create([
        'id' => (string) Str::uuid(),
        'billable_type' => $fixture['customer']->getMorphClass(),
        'billable_id' => (string) $fixture['customer']->getKey(),
        'type' => 'default',
        'chip_id' => 'sub_' . Str::uuid(),
        'chip_status' => SubscriptionStatus::Active,
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'ends_at' => null,
    ]);

    expect(fn () => app(ChangeCustomerSubscription::class)->cancelManyForOwner($fixture['admin'], [
        ['gateway' => 'chip', 'id' => (string) $fixture['subscription']->getKey()],
        ['gateway' => 'chip', 'id' => (string) Str::uuid()],
    ]))->toThrow(AuthorizationException::class);

    expect($fixture['subscription']->fresh()?->ends_at)->toBeNull()
        ->and($other->fresh()?->ends_at)->toBeNull();

    Event::assertNotDispatched(SubscriptionCanceled::class);
});

it('keeps portal self-service lookups bound to the authenticated billable', function (): void {
    $fixture = adminOwnerSubscriptionFixture();

    app()->instance(SubscriptionPolicy::class, permissiveSubscriptionPolicy());

    expect(fn () => app(ChangeCustomerSubscription::class)->cancel(
        $fixture['admin'],
        'chip',
        (string) $fixture['subscription']->getKey(),
    ))->toThrow(AuthorizationException::class);
});

it('dispatches subscription events for owner-scoped transitions', function (): void {
    $fixture = adminOwnerSubscriptionFixture();

    app()->instance(SubscriptionPolicy::class, permissiveSubscriptionPolicy());
    Event::fake([SubscriptionCanceled::class]);

    app(ChangeCustomerSubscription::class)->cancelForOwner(
        $fixture['admin'],
        'chip',
        (string) $fixture['subscription']->getKey(),
    );

    expect($fixture['subscription']->fresh()?->ends_at)->not->toBeNull();

    Event::assertDispatched(SubscriptionCanceled::class);
});
