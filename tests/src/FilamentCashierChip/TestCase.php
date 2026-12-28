<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentCashierChip;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\CashierChipServiceProvider;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem;
use AIArmada\CashierChip\Testing\FakeChipCollectService;
use AIArmada\Chip\ChipServiceProvider;
use AIArmada\Commerce\Tests\FilamentCashierChip\Fixtures\TestPanelProvider;
use AIArmada\Commerce\Tests\FilamentCashierChip\Fixtures\User;
use AIArmada\Commerce\Tests\Support\RefreshPostgresDatabase;
use AIArmada\CommerceSupport\SupportServiceProvider as CommerceSupportServiceProvider;
use AIArmada\FilamentCashierChip\FilamentCashierChipServiceProvider;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use DateInterval;
use Filament\FilamentServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Support\SupportServiceProvider as FilamentSupportServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\Permission\PermissionServiceProvider;

abstract class TestCase extends Orchestra
{
    use RefreshPostgresDatabase;

    protected $enablesPackageDiscoveries = false;

    protected ?FakeChipCollectService $fakeChip = null;

    protected function setUp(): void
    {
        parent::setUp();

        Cashier::useCustomerModel(User::class);
        Cashier::useSubscriptionModel(Subscription::class);
        Cashier::useSubscriptionItemModel(SubscriptionItem::class);

        $this->fakeChip = Cashier::fake();
    }

    protected function tearDown(): void
    {
        if ($this->fakeChip !== null) {
            Cashier::unfake();
        }

        parent::tearDown();
    }

    public function ignorePackageDiscoveriesFrom()
    {
        return ['*'];
    }

    protected function getPackageProviders($app): array
    {
        return [
            BladeHeroiconsServiceProvider::class,
            BladeIconsServiceProvider::class,
            CommerceSupportServiceProvider::class,
            FilamentSupportServiceProvider::class,
            FilamentServiceProvider::class,
            NotificationsServiceProvider::class,
            LivewireServiceProvider::class,
            ChipServiceProvider::class,
            CashierChipServiceProvider::class,
            PermissionServiceProvider::class,
            FilamentCashierChipServiceProvider::class,
            TestPanelProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('app.env', 'testing');
        $app['config']->set('database.default', 'testing');

        $app['config']->set('database.connections.testing', $this->postgresConfiguration());

        $app['config']->set('session.driver', 'array');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.array', [
            'driver' => 'array',
            'serialize' => false,
        ]);

        $app['config']->set('permission.models.permission', Permission::class);
        $app['config']->set('permission.models.role', Role::class);
        $app['config']->set('permission.table_names', [
            'roles' => 'roles',
            'permissions' => 'permissions',
            'model_has_permissions' => 'model_has_permissions',
            'model_has_roles' => 'model_has_roles',
            'role_has_permissions' => 'role_has_permissions',
        ]);
        $app['config']->set('permission.column_names', [
            'role_pivot_key' => 'role_id',
            'permission_pivot_key' => 'permission_id',
            'model_morph_key' => 'model_id',
            'team_foreign_key' => 'team_id',
        ]);
        $app['config']->set('permission.cache', [
            'key' => 'spatie.permission.cache',
            'store' => 'array',
            'expiration_time' => DateInterval::createFromDateString('24 hours'),
        ]);

        $app['config']->set('chip.collect.api_key', 'test_secret_key');
        $app['config']->set('chip.collect.brand_id', 'test_brand_id');
        $app['config']->set('chip.environment', 'sandbox');

        $app['config']->set('cashier-chip.currency', 'MYR');
        $app['config']->set('cashier-chip.currency_locale', 'ms_MY');
        $app['config']->set('cashier-chip.webhooks.secret', 'test_webhook_secret');
        $app['config']->set('cashier-chip.webhooks.verify_signature', false);
        $app['config']->set('cashier-chip.owner.enabled', false);
        $app['config']->set('cashier-chip.owner.include_global', false);
        $app['config']->set('cashier-chip.owner.auto_assign_on_create', true);
        $app['config']->set('cashier-chip.owner.validate_billable_owner', false);

        $app['config']->set('filament-cashier-chip.navigation.group', 'Billing');
        $app['config']->set('filament-cashier-chip.navigation.badge_color', 'success');
        $app['config']->set('filament-cashier-chip.tables.polling_interval', '45s');
        $app['config']->set('filament-cashier-chip.tables.amount_precision', 2);

        $app['config']->set('filament-cashier-chip.resources.navigation_sort.subscriptions', 10);
        $app['config']->set('filament-cashier-chip.resources.navigation_sort.customers', 20);
        $app['config']->set('filament-cashier-chip.resources.navigation_sort.invoices', 30);

        $app['config']->set('filament-cashier-chip.features.subscriptions', true);
        $app['config']->set('filament-cashier-chip.features.customers', true);
        $app['config']->set('filament-cashier-chip.features.invoices', true);
        $app['config']->set('filament-cashier-chip.features.dashboard_widgets', true);

        $app['config']->set('filament-cashier-chip.features.dashboard.widgets.mrr', true);
        $app['config']->set('filament-cashier-chip.features.dashboard.widgets.active_subscribers', true);
        $app['config']->set('filament-cashier-chip.features.dashboard.widgets.churn_rate', true);
        $app['config']->set('filament-cashier-chip.features.dashboard.widgets.attention_required', true);
        $app['config']->set('filament-cashier-chip.features.dashboard.widgets.revenue_chart', true);
        $app['config']->set('filament-cashier-chip.features.dashboard.widgets.subscription_distribution', true);
        $app['config']->set('filament-cashier-chip.features.dashboard.widgets.trial_conversions', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('phone')->nullable();
                $table->string('chip_id')->nullable()->index();
                $table->timestamp('trial_ends_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('webhook_calls')) {
            (require __DIR__ . '/../../../packages/commerce-support/database/migrations/1970_01_01_000004_create_webhook_calls_table.php.stub')->up();
        }

        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/cashier-chip/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/chip/database/migrations');
    }

    protected function createUser(array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ], $attributes));
    }
}
