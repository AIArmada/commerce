<?php

declare(strict_types=1);

use AIArmada\Cashier\CashierServiceProvider;
use AIArmada\Cashier\Policies\SubscriptionPolicy;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\CashierChip\CashierChipServiceProvider;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription as ChipSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem as ChipSubscriptionItem;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\ChipBillableUser;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\TenantRecord;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentCashier\FilamentCashierPlugin;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Pages\ListSubscriptions;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;

if (! function_exists('listSubscriptionsRuntimePanel')) {
    function listSubscriptionsRuntimePanel(): void
    {
        $panel = Panel::make()
            ->id('cashier-subscription-list')
            ->path('cashier-subscription-list');

        $panel->plugin(FilamentCashierPlugin::make());
        app(PanelRegistry::class)->register($panel);

        Route::name('filament.' . $panel->getId() . '.')
            ->prefix($panel->getPath())
            ->group(function () use ($panel): void {
                UnifiedSubscriptionResource::registerRoutes($panel);
            });

        filament()->setCurrentPanel($panel);
    }
}

beforeEach(function (): void {
    app()->register(CashierServiceProvider::class);
    app()->register(CashierChipServiceProvider::class);

    config()->set('cashier.gateways', [
        'stripe' => [
            'driver' => 'stripe',
            'label' => 'Stripe',
            'icon' => 'heroicon-o-credit-card',
            'color' => 'indigo',
            'dashboard_url' => 'https://dashboard.stripe.com',
        ],
        'chip' => [
            'driver' => 'chip',
            'label' => 'CHIP',
            'icon' => 'heroicon-o-cube',
            'color' => 'emerald',
            'dashboard_url' => 'https://gate.chip-in.asia',
        ],
    ]);
});

it('lists subscriptions across billables and applies tabs and filters', function (): void {
    if (! Schema::hasTable('cashier_chip_subscriptions')) {
        Schema::create('cashier_chip_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('billable');
            $table->nullableMorphs('owner');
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
            $table->nullableMorphs('owner');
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
            $table->id();
            $table->foreignId('user_id');
            $table->string('name');
            $table->timestamps();
        });
    }

    /** @var class-string<Model> $userModel */
    $userModel = ChipBillableUser::class;
    $user = $userModel::query()->create([
        'name' => 'Subscriptions',
        'email' => 'subscriptions@example.com',
        'password' => bcrypt('secret'),
    ]);

    $otherUser = $userModel::query()->create([
        'name' => 'Other Subscriptions',
        'email' => 'other-subscriptions@example.com',
        'password' => bcrypt('secret'),
    ]);

    $team = TenantRecord::query()->create([
        'user_id' => $user->getKey(),
        'name' => 'Team A',
    ]);

    // Align owner context with the shared team so both billables are in scope.
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($team));

    Auth::guard()->setUser($user);

    CashierChip::useCustomerModel($userModel);
    CashierChip::useSubscriptionModel(ChipSubscription::class);
    CashierChip::useSubscriptionItemModel(ChipSubscriptionItem::class);

    $user->linkChipCustomerToOwner($team);
    $otherUser->linkChipCustomerToOwner($team);

    $activeId = (string) Str::uuid();
    ChipSubscription::query()->create([
        'id' => $activeId,
        'billable_type' => $otherUser->getMorphClass(),
        'billable_id' => (string) $otherUser->getKey(),
        'type' => 'default',
        'chip_id' => 'sub_' . $activeId,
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

    $canceledId = (string) Str::uuid();
    ChipSubscription::query()->create([
        'id' => $canceledId,
        'billable_type' => $user->getMorphClass(),
        'billable_id' => (string) $user->getKey(),
        'type' => 'default',
        'chip_id' => 'sub_' . $canceledId,
        'chip_status' => SubscriptionStatus::Canceled,
        'chip_price' => 'price_basic_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'trial_ends_at' => null,
        'next_billing_at' => null,
        'ends_at' => Carbon::now()->addDays(5),
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]);

    app()->instance(SubscriptionPolicy::class, new class extends SubscriptionPolicy
    {
        public function view(Model $user, Model $subscription): bool
        {
            return true;
        }
    });

    listSubscriptionsRuntimePanel();

    $component = Livewire::test(ListSubscriptions::class)->assertOk();
    $page = $component->instance();

    $tabs = $page->getTabs();
    expect($tabs)->toHaveKeys(['all', 'chip', 'active', 'issues']);

    $records = $page->getTableRecords();
    expect($records)->toHaveCount(2);
    expect($records->pluck('userId')->all())->toContain(
        (string) $user->getKey(),
        (string) $otherUser->getKey(),
    );
    expect($page->getTableRecordKey($records->first()))->toContain('chip-');
    expect($page->getTableRecordKey(['gateway' => 'chip', 'id' => 'abc']))->toBe('chip-abc');

    $component->set('activeTab', 'active');
    expect($component->instance()->getTableRecords())->toHaveCount(2);

    $component->set('activeTab', 'issues');
    expect($component->instance()->getTableRecords())->toHaveCount(0);

    $component->set('activeTab', 'all');
    $component->filterTable('status', 'grace_period');
    expect($component->instance()->getTableRecords())->toHaveCount(1);
});
