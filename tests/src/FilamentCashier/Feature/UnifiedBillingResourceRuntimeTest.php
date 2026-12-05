<?php

declare(strict_types=1);

use AIArmada\Cashier\CashierServiceProvider;
use AIArmada\Cashier\Policies\SubscriptionPolicy;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\CashierChip\CashierChipServiceProvider;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription as ChipSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem as ChipSubscriptionItem;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\ChipBillableUser;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\TenantRecord;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentCashier\FilamentCashierPlugin;
use AIArmada\FilamentCashier\Resources\UnifiedInvoiceResource;
use AIArmada\FilamentCashier\Resources\UnifiedInvoiceResource\Pages\ListInvoices;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Pages\ListSubscriptions;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Pages\ViewSubscription;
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

    filament()->setCurrentPanel('admin');

    $panel = Panel::make()
        ->id('cashier-runtime')
        ->path('cashier-runtime');

    $panel->plugin(FilamentCashierPlugin::make());
    app(PanelRegistry::class)->register($panel);
    Route::name('filament.' . $panel->getId() . '.')
        ->prefix($panel->getPath())
        ->group(function () use ($panel): void {
            UnifiedSubscriptionResource::registerRoutes($panel);
            UnifiedInvoiceResource::registerRoutes($panel);
        });
    filament()->setCurrentPanel($panel);
});

afterEach(function (): void {
    Mockery::close();
});

function unifiedRuntimeFixture(): array
{
    $admin = ChipBillableUser::query()->create([
        'name' => 'Runtime Admin',
        'email' => 'runtime-admin@example.com',
        'password' => bcrypt('secret'),
    ]);

    $customer = ChipBillableUser::query()->create([
        'name' => 'Runtime Customer',
        'email' => 'runtime-customer@example.com',
        'password' => bcrypt('secret'),
    ]);

    $owner = TenantRecord::query()->create([
        'user_id' => $admin->getKey(),
        'name' => 'Runtime Team',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    Auth::guard()->setUser($admin);

    CashierChip::useCustomerModel(ChipBillableUser::class);
    CashierChip::useSubscriptionModel(ChipSubscription::class);
    CashierChip::useSubscriptionItemModel(ChipSubscriptionItem::class);

    $admin->linkChipCustomerToOwner($owner);
    $customer->linkChipCustomerToOwner($owner);

    $subscription = ChipSubscription::query()->create([
        'id' => (string) Str::uuid(),
        'billable_type' => $customer->getMorphClass(),
        'billable_id' => (string) $customer->getKey(),
        'type' => 'default',
        'chip_id' => 'sub_' . Str::uuid(),
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_runtime_monthly',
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

function unifiedRuntimePolicy(): SubscriptionPolicy
{
    return new class extends SubscriptionPolicy
    {
        public function view(Model $user, Model $subscription): bool
        {
            return true;
        }

        public function viewBillable(Model $user, Model $billable): bool
        {
            return true;
        }

        public function create(Model $user, Model $billable): bool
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

it('mounts and renders the subscription list through the native table data source', function (): void {
    $fixture = unifiedRuntimeFixture();
    app()->instance(SubscriptionPolicy::class, unifiedRuntimePolicy());

    Livewire::test(ListSubscriptions::class)
        ->assertOk()
        ->assertSee('price_runtime_monthly');
});

it('runs a row cancel action from a rendered subscription table', function (): void {
    $fixture = unifiedRuntimeFixture();
    app()->instance(SubscriptionPolicy::class, unifiedRuntimePolicy());

    Livewire::test(ListSubscriptions::class)
        ->assertOk()
        ->callTableAction('cancel', 'chip-' . $fixture['subscription']->getKey());

    expect($fixture['subscription']->fresh()?->ends_at)->not->toBeNull();
});

it('reauthorizes and hydrates the subscription detail page around a header action', function (): void {
    $fixture = unifiedRuntimeFixture();
    app()->instance(SubscriptionPolicy::class, unifiedRuntimePolicy());

    Livewire::test(ViewSubscription::class, ['record' => 'chip-' . $fixture['subscription']->getKey()])
        ->assertOk()
        ->assertSee('price_runtime_monthly')
        ->callAction('cancel');

    expect($fixture['subscription']->fresh()?->ends_at)->not->toBeNull();
});

it('validates and mutates a deduplicated bulk subscription selection', function (): void {
    $fixture = unifiedRuntimeFixture();
    app()->instance(SubscriptionPolicy::class, unifiedRuntimePolicy());

    $second = ChipSubscription::query()->create([
        'id' => (string) Str::uuid(),
        'billable_type' => $fixture['customer']->getMorphClass(),
        'billable_id' => (string) $fixture['customer']->getKey(),
        'type' => 'default',
        'chip_id' => 'sub_' . Str::uuid(),
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_runtime_second',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'ends_at' => null,
    ]);

    $firstKey = 'chip-' . $fixture['subscription']->getKey();
    $secondKey = 'chip-' . $second->getKey();

    Livewire::test(ListSubscriptions::class)
        ->assertOk()
        ->callTableBulkAction('cancel', [$firstKey, $secondKey, $firstKey]);

    expect($fixture['subscription']->fresh()?->ends_at)->not->toBeNull()
        ->and($second->fresh()?->ends_at)->not->toBeNull();
});

it('renders and exports a scoped invoice selection', function (): void {
    $fixture = unifiedRuntimeFixture();
    app()->instance(SubscriptionPolicy::class, unifiedRuntimePolicy());

    $purchase = new Purchase;
    $purchase->forceFill([
        'id' => (string) Str::uuid(),
        'type' => 'purchase',
        'created_on' => Carbon::now()->timestamp,
        'updated_on' => Carbon::now()->timestamp,
        'client' => ['email' => $fixture['customer']->email],
        'purchase' => ['amount' => 2500, 'currency' => 'MYR', 'total' => 2500],
        'brand_id' => (string) Str::uuid(),
        'company_id' => null,
        'user_id' => null,
        'billing_template_id' => null,
        'client_id' => null,
        'payment' => null,
        'issuer_details' => [],
        'transaction_data' => [],
        'status_history' => [],
        'status' => 'paid',
        'viewed_on' => null,
        'send_receipt' => false,
        'is_test' => true,
        'is_recurring_token' => false,
        'recurring_token' => null,
        'skip_capture' => false,
        'force_recurring' => false,
        'reference' => 'INV-RUNTIME-1',
        'reference_generated' => null,
        'notes' => null,
        'issued' => null,
        'due' => null,
        'refund_availability' => 'all',
        'refundable_amount' => 0,
        'currency_conversion' => null,
        'payment_method_whitelist' => null,
        'success_redirect' => null,
        'failure_redirect' => null,
        'cancel_redirect' => null,
        'success_callback' => null,
        'invoice_url' => null,
        'checkout_url' => null,
        'direct_post_url' => null,
        'creator_agent' => null,
        'platform' => 'api',
        'product' => 'purchases',
        'created_from_ip' => null,
        'marked_as_paid' => true,
        'order_id' => null,
        'metadata' => [
            'billable_type' => $fixture['customer']->getMorphClass(),
            'billable_id' => (string) $fixture['customer']->getKey(),
        ],
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]);
    $purchase->save();

    Auth::guard()->setUser($fixture['customer']);

    $component = Livewire::test(ListInvoices::class)
        ->assertOk()
        ->assertSee('chip_inv_2');

    $records = $component->instance()->getTableRecords();
    $key = $component->instance()->getTableRecordKey($records->first());

    $component->callTableBulkAction('export', [$key]);
});

it('keeps owner-wide subscription lists self-only under the default policy', function (): void {
    $fixture = unifiedRuntimeFixture();

    $component = Livewire::test(ListSubscriptions::class)->assertOk();

    expect($component->instance()->getTableRecords())->toBeEmpty();
});
