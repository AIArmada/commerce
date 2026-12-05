<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests;

use AIArmada\Addressing\AddressingServiceProvider;
use AIArmada\AffiliateNetwork\AffiliateNetworkServiceProvider;
use AIArmada\Affiliates\AffiliatesServiceProvider;
use AIArmada\Authz\AuthzServiceProvider;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Cart\CartServiceProvider;
use AIArmada\Cart\Facades\Cart;
use AIArmada\Checkout\CheckoutServiceProvider;
use AIArmada\Chip\ChipServiceProvider;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContextTeamResolver;
use AIArmada\CommerceSupport\SupportServiceProvider;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Communications\CommunicationsServiceProvider;
use AIArmada\Contacting\ContactingServiceProvider;
use AIArmada\Customers\CustomersServiceProvider;
use AIArmada\Docs\DocsServiceProvider;
use AIArmada\Docs\Numbering\Strategies\DefaultNumberStrategy;
use AIArmada\Engagement\EngagementServiceProvider;
use AIArmada\Events\EventsServiceProvider;
use AIArmada\Filament\Communications\FilamentCommunicationsServiceProvider;
use AIArmada\FilamentAddressing\FilamentAddressingServiceProvider;
use AIArmada\FilamentAffiliateNetwork\FilamentAffiliateNetworkServiceProvider;
use AIArmada\FilamentAffiliates\FilamentAffiliatesServiceProvider;
use AIArmada\FilamentAuthz\FilamentAuthzServiceProvider;
use AIArmada\FilamentCart\FilamentCartServiceProvider;
use AIArmada\FilamentCashier\FilamentCashierServiceProvider;
use AIArmada\FilamentChip\FilamentChipServiceProvider;
use AIArmada\FilamentContacting\FilamentContactingServiceProvider;
use AIArmada\FilamentDocs\FilamentDocsServiceProvider;
use AIArmada\FilamentEngagement\FilamentEngagementServiceProvider;
use AIArmada\FilamentEvents\FilamentEventsServiceProvider;
use AIArmada\FilamentGrowth\FilamentGrowthServiceProvider;
use AIArmada\FilamentLinks\FilamentLinksServiceProvider;
use AIArmada\FilamentReferences\FilamentReferencesServiceProvider;
use AIArmada\FilamentRewards\FilamentRewardsServiceProvider;
use AIArmada\FilamentSeating\FilamentSeatingServiceProvider;
use AIArmada\FilamentShipping\FilamentShippingServiceProvider;
use AIArmada\FilamentSignals\FilamentSignalsServiceProvider;
use AIArmada\FilamentTicketing\FilamentTicketingServiceProvider;
use AIArmada\FilamentVouchers\FilamentVouchersServiceProvider;
use AIArmada\Growth\GrowthServiceProvider;
use AIArmada\Jnt\JntServiceProvider;
use AIArmada\Links\LinksServiceProvider;
use AIArmada\Moderation\ModerationServiceProvider;
use AIArmada\Orders\Drivers\SpatieOrderDocumentRenderer;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\Platform\FeatureCatalog as OrdersFeatureCatalog;
use AIArmada\Orders\Platform\FeatureModule as OrdersFeatureModule;
use AIArmada\Orders\Runtime\OrderDocumentRenderer;
use AIArmada\Products\ProductsServiceProvider;
use AIArmada\References\ReferencesServiceProvider;
use AIArmada\Rewards\RewardsServiceProvider;
use AIArmada\Seating\SeatingServiceProvider;
use AIArmada\Shipping\Facades\Shipping;
use AIArmada\Shipping\ShippingServiceProvider;
use AIArmada\Signals\SignalsServiceProvider;
use AIArmada\Ticketing\TicketingServiceProvider;
use AIArmada\Vouchers\Facades\Voucher;
use AIArmada\Vouchers\VoucherServiceProvider;
use BackedEnum;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use DateInterval;
use DateTimeInterface;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashServiceProvider;
use Illuminate\Session\SessionServiceProvider;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationServiceProvider;
use Illuminate\View\ViewServiceProvider;
use Livewire\LivewireServiceProvider;
use LogicException;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Spatie\LaravelData\Support\Creation\ValidationStrategy;
use Spatie\LaravelData\Transformers\ArrayableTransformer;
use Spatie\LaravelData\Transformers\DateTimeInterfaceTransformer;
use Spatie\LaravelData\Transformers\EnumTransformer;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\PermissionServiceProvider;
use Spatie\Sluggable\SluggableServiceProvider;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Model::reguard();

        Factory::guessFactoryNamesUsing(function (string $modelName) {
            return Str::replace('Models', 'Database\\Factories', $modelName) . 'Factory';
        });

        $this->app['session']->start();

        $this->app['view']->share('errors', tap(new ViewErrorBag, static function (ViewErrorBag $bag): void {
            $bag->put('default', new MessageBag);
        }));

        $this->setUpDatabase();

        $this->bindDefaultOwnerResolver();

        $catalog = OrdersFeatureCatalog::load(__DIR__ . '/../../packages/orders', 'AIArmada\\Orders');
        foreach (array_keys($catalog['features']) as $feature) {
            $module = $this->app->make('AIArmada\\Orders\\Features\\' . $feature . '\\FeatureModule');
            if (! $module instanceof OrdersFeatureModule) {
                throw new LogicException('Invalid Orders feature module: ' . $feature);
            }
            $module->register($this->app);
        }

        $this->app['view']->addNamespace('orders', __DIR__ . '/../../packages/orders/resources/views');
        $this->app->bind(OrderDocumentRenderer::class, SpatieOrderDocumentRenderer::class);

        config()->set('chip.owner.enabled', false);
        config()->set('chip.owner.include_global', false);
        config()->set('chip.owner.auto_assign_on_create', true);
    }

    private function bindDefaultOwnerResolver(): void
    {
        $owner = User::query()->create([
            'name' => 'Default Owner',
            'email' => 'default-owner@example.com',
            'password' => 'secret',
        ]);

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    }

    protected function getPackageProviders($app): array
    {
        return [
            LaravelDataServiceProvider::class,
            LaravelSettingsServiceProvider::class,
            SupportServiceProvider::class,
            EventServiceProvider::class,
            SessionServiceProvider::class,
            ViewServiceProvider::class,
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            HashServiceProvider::class,
            CacheServiceProvider::class,
            DatabaseServiceProvider::class,
            TranslationServiceProvider::class,
            ValidationServiceProvider::class,
            LivewireTestingServiceProvider::class,
            LivewireServiceProvider::class,
            \Filament\Support\SupportServiceProvider::class,
            ActionsServiceProvider::class,
            SchemasServiceProvider::class,
            FormsServiceProvider::class,
            TablesServiceProvider::class,
            FilamentServiceProvider::class,
            NotificationsServiceProvider::class,
            CartServiceProvider::class,
            CheckoutServiceProvider::class,
            ChipServiceProvider::class,
            JntServiceProvider::class,
            DocsServiceProvider::class,
            EventsServiceProvider::class,
            EngagementServiceProvider::class,
            FilamentEngagementServiceProvider::class,
            FilamentEventsServiceProvider::class,
            SignalsServiceProvider::class,
            GrowthServiceProvider::class,
            FilamentDocsServiceProvider::class,
            FilamentSignalsServiceProvider::class,
            FilamentGrowthServiceProvider::class,
            ContactingServiceProvider::class,
            FilamentContactingServiceProvider::class,
            CustomersServiceProvider::class,
            VoucherServiceProvider::class,
            FilamentCartServiceProvider::class,
            FilamentChipServiceProvider::class,
            PermissionServiceProvider::class,
            SluggableServiceProvider::class,
            AuthzServiceProvider::class,
            FilamentAuthzServiceProvider::class,
            FilamentRewardsServiceProvider::class,
            FilamentVouchersServiceProvider::class,
            AddressingServiceProvider::class,
            AffiliatesServiceProvider::class,
            FilamentAffiliatesServiceProvider::class,
            AffiliateNetworkServiceProvider::class,
            FilamentAffiliateNetworkServiceProvider::class,
            FilamentAddressingServiceProvider::class,
            ShippingServiceProvider::class,
            ProductsServiceProvider::class,
            SeatingServiceProvider::class,
            CommunicationsServiceProvider::class,
            FilamentCommunicationsServiceProvider::class,
            ModerationServiceProvider::class,
            ReferencesServiceProvider::class,
            FilamentReferencesServiceProvider::class,
            RewardsServiceProvider::class,
            LinksServiceProvider::class,
            FilamentLinksServiceProvider::class,
            FilamentShippingServiceProvider::class,
            FilamentCashierServiceProvider::class,
            TicketingServiceProvider::class,
            FilamentSeatingServiceProvider::class,
            FilamentTicketingServiceProvider::class,
            TestPanelProvider::class,
        ];
    }

    protected function getPackageAliases($app): array
    {
        return [
            'Cart' => Cart::class,
            'Voucher' => Voucher::class,
            'Shipping' => Shipping::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('app.env', 'testing');
        $app['config']->set('app.url', 'http://localhost');
        $app['config']->set('database.default', 'testing');

        $schemaFile = $app->databasePath('schema/testing-schema.sql');
        if (file_exists($schemaFile) && filesize($schemaFile) <= 5) {
            @unlink($schemaFile);
        }

        $app['config']->set('cart.money.default_currency', 'USD');

        $app['config']->set('affiliates.registration.approval_mode', 'admin');

        $app['config']->set('database.connections.testing', PostgresTestDatabase::freshConfiguration());

        $app['config']->set('activitylog.default_auth_driver', null);
        $app['config']->set('activitylog.enabled', false);

        $app['config']->set('session.driver', 'array');
        $app['config']->set('session.lifetime', 120);
        $app['config']->set('session.expire_on_close', false);
        $app['config']->set('session.encrypt', false);
        $app['config']->set('session.files', storage_path('framework/sessions'));
        $app['config']->set('session.connection', null);
        $app['config']->set('session.table', 'sessions');
        $app['config']->set('session.store', null);
        $app['config']->set('session.lottery', [2, 100]);
        $app['config']->set('session.cookie', 'laravel_session');
        $app['config']->set('session.path', '/');
        $app['config']->set('session.domain', null);
        $app['config']->set('session.secure', false);
        $app['config']->set('session.http_only', true);
        $app['config']->set('session.same_site', 'lax');

        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.array', [
            'driver' => 'array',
            'serialize' => false,
        ]);

        $app['config']->set('cart.cache.store', 'array');

        $app['config']->set('data.date_format', DATE_ATOM);
        $app['config']->set('data.date_timezone', null);
        $app['config']->set('data.max_transformation_depth', 512);
        $app['config']->set('data.throw_when_max_transformation_depth_reached', true);
        $app['config']->set('data.features.cast_and_transform_iterables', true);
        $app['config']->set('data.transformers', [
            DateTimeInterface::class => DateTimeInterfaceTransformer::class,
            Arrayable::class => ArrayableTransformer::class,
            BackedEnum::class => EnumTransformer::class,
        ]);
        $app['config']->set('data.casts', [
            DateTimeInterface::class => DateTimeInterfaceCast::class,
            BackedEnum::class => EnumCast::class,
        ]);

        $app['config']->set('cart.storage', 'database');
        $app['config']->set('cart.database.connection', 'testing');
        $app['config']->set('cart.database.table', 'carts');
        $app['config']->set('cart.events', true);

        $app['config']->set('docs.types', [
            'invoice' => [
                'default_template' => 'doc-default',
                'numbering' => [
                    'strategy' => DefaultNumberStrategy::class,
                    'prefix' => 'INV',
                ],
            ],
            'receipt' => [
                'default_template' => 'doc-default',
                'numbering' => [
                    'strategy' => DefaultNumberStrategy::class,
                    'prefix' => 'RCP',
                ],
            ],
            'credit_note' => [
                'default_template' => 'doc-default',
                'numbering' => [
                    'strategy' => DefaultNumberStrategy::class,
                    'prefix' => 'CN',
                ],
            ],
        ]);
        $app['config']->set('docs.numbering.format', [
            'date_format' => 'Ymd',
            'separator' => '-',
            'use_sequence' => true,
            'sequence_padding' => 5,
        ]);
        $app['config']->set('chip.collect.api_key', 'test_secret_key');
        $app['config']->set('chip.collect.brand_id', 'test_brand_id');
        $app['config']->set('chip.environment', 'sandbox');
        $app['config']->set('chip.send.api_key', 'test_api_key');
        $app['config']->set('chip.send.api_secret', 'test_send_secret');
        $app['config']->set('chip.collect.public_key', 'test_public_key');

        $app['config']->set('addressing.owner.enabled', true);
        $app['config']->set('contacting.owner.enabled', true);
        $app['config']->set('feedback.owner.enabled', true);
        $app['config']->set('membership.owner.enabled', true);
        $app['config']->set('references.owner.enabled', true);
        $app['config']->set('referrals.owner.enabled', true);
        $app['config']->set('ticketing.owner.enabled', true);
        $app['config']->set('orders.owner.enabled', true);
        $app['config']->set('orders.owner.include_global', false);
        $app['config']->set('products.owner.enabled', true);
        $app['config']->set('products.owner.include_global', false);
        $app['config']->set('events.owner.enabled', true);
        $app['config']->set('events.owner.include_global', false);
        $app['config']->set('events.owner.auto_assign_on_create', true);
        $app['config']->set('engagement.owner.enabled', true);
        $app['config']->set('engagement.owner.include_global', false);
        $app['config']->set('engagement.owner.auto_assign_on_create', true);
        $app['config']->set('growth.owner.enabled', true);
        $app['config']->set('growth.owner.include_global', false);
        $app['config']->set('promotions.owner.enabled', true);
        $app['config']->set('rewards.owner.enabled', true);
        $app['config']->set('rewards.owner.include_global', false);
        $app['config']->set('rewards.owner.auto_assign_on_create', true);
        $app['config']->set('rewards.outcomes', ['contribution', 'attendance', 'referral', 'registration', 'person_follow', 'org_follow', 'series_follow', 'reference_follow', 'saved_search', 'saved_item', 'rsvp']);
        $app['config']->set('rewards.moderated_outcomes', ['contribution']);
        $app['config']->set('rewards.recipient_types', ['user']);
        $app['config']->set('rewards.payouts.methods', ['manual']);
        $app['config']->set('promotions.owner.include_global', false);
        $app['config']->set('signals.owner.enabled', true);
        $app['config']->set('signals.owner.include_global', false);
        $app['config']->set('cashier-chip.owner.enabled', true);
        $app['config']->set('cashier-chip.owner.include_global', false);
        $app['config']->set('customers.owner.enabled', true);
        $app['config']->set('customers.owner.include_global', false);
        $app['config']->set('chip.owner.enabled', false);
        $app['config']->set('chip.owner.include_global', false);
        $app['config']->set('chip.owner.auto_assign_on_create', true);

        $app['config']->set('communications.owner.enabled', true);
        $app['config']->set('communications.owner.include_global', false);
        $app['config']->set('communications.owner.auto_assign_on_create', true);
        $app['config']->set('communications.features.native_capture', true);
        $app['config']->set('communications.cache.idempotency_store', 'array');

        $app['config']->set('filament-communications.navigation.group', 'Communications');

        $app['config']->set('jnt.environment', 'testing');
        $app['config']->set('jnt.api_account', '640826271705595946');
        $app['config']->set('jnt.private_key', '8e88c8477d4e4939859c560192fcafbc');
        $app['config']->set('jnt.customer_code', 'test_customer_code');
        $app['config']->set('jnt.password', 'test_password');

        $app['config']->set('filament-chip.navigation.group', 'CHIP Operations');
        $app['config']->set('filament-chip.navigation.badge_color', 'primary');
        $app['config']->set('filament-chip.polling_interval', '45s');

        $app['config']->set('vouchers.redemption', [
            'manual_requires_flag' => true,
            'manual_channel' => 'manual',
        ]);

        $app['config']->set('vouchers.stacking.mode', 'sequential');

        $app['config']->set('affiliate-network.owner.enabled', false);
        $app['config']->set('affiliate-network.owner.include_global', false);
        $app['config']->set('affiliate-network.owner.auto_assign_on_create', true);
        $app['config']->set('affiliate-network.database.table_prefix', 'affiliate_network_');

        $app['config']->set('affiliate-network.fees.default_bp', 0);
        $app['config']->set('moderation.owner.enabled', true);

        $app['config']->set('links.owner.enabled', true);
        $app['config']->set('links.owner.include_global', false);
        $app['config']->set('links.owner.auto_assign_on_create', true);

        $app['config']->set('seating.owner.enabled', true);
        $app['config']->set('seating.owner.include_global', false);
        $app['config']->set('seating.owner.auto_assign_on_create', true);

        $app['config']->set('events.integrations.order_model', Order::class);
        $app['config']->set('events.integrations.order_item_model', OrderItem::class);
        $app['config']->set('events.sync.classifications_to_facets', true);
        $app['config']->set('events.sync.audiences_to_facets', true);
        $app['config']->set('docs.database.table_prefix', '');
        $app['config']->set('docs.database.tables.doc_templates', 'doc_templates');
        $app['config']->set('docs.database.tables.docs', 'docs');
        // Spatie data config — not merged by provider when config is cached
        $app['config']->set('data.validation_strategy', ValidationStrategy::OnlyRequests->value);
        $app['config']->set('customers.database.tables.customers', 'customers');
        $app['config']->set('ticketing.defaults.pass_no_prefix', 'PASS-');
        $app['config']->set('ticketing.database.tables.passes', 'ticket_passes');
        $app['config']->set('ticketing.database.tables.pass_holders', 'ticket_pass_holders');
        $app['config']->set('ticketing.database.tables.pass_transfers', 'ticket_pass_transfers');

        $app['config']->set('permission.models.permission', Permission::class);
        $app['config']->set('permission.models.role', Role::class);
        $app['config']->set('permission.teams', true);
        $app['config']->set('permission.team_resolver', OwnerContextTeamResolver::class);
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

        $app['config']->set('commerce-support.owner.team_type', User::class);

        $app['config']->set('authz.guards', ['web', 'admin']);
        $app['config']->set('authz.super_admin_role', 'Super Admin');

        $app['config']->set('media-library.media_model', Media::class);
        $app['config']->set('media-library.disk_name', 'public');

        $app['config']->set('engagement.database.table_prefix', 'engagement_');

        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('auth.guards.web.driver', 'authz-session');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/commerce-support');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/addressing/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/chip/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/vouchers/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/shipping/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/affiliates/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/affiliate-network/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/docs/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/promotions/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/rewards/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/orders/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/pricing/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/cashier-chip/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/growth/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/products/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/inventory/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/tax/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/cart/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/filament-cart/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/events/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/engagement/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/signals/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/customers/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/checkout/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/communications/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/moderation/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/references/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/seating/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/ticketing/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../packages/links/database/migrations');
    }

    protected function setUpDatabase(): void
    {
        Schema::dropIfExists('media');
        Schema::create('media', function (Blueprint $table): void {
            $table->id();
            $table->morphs('model');
            $table->uuid()->nullable()->unique();
            $table->string('collection_name');
            $table->string('name');
            $table->string('file_name');
            $table->string('mime_type')->nullable();
            $table->string('disk');
            $table->string('conversions_disk')->nullable();
            $table->unsignedBigInteger('size');
            $table->jsonb('manipulations');
            $table->jsonb('custom_properties');
            $table->jsonb('generated_conversions');
            $table->jsonb('responsive_images');
            $table->unsignedInteger('order_column')->nullable()->index();
            $table->nullableTimestamps();
        });

        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->uuidMorphs('notifiable');
            $table->jsonb('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::dropIfExists('role_has_permissions');
        Schema::dropIfExists('model_has_roles');
        Schema::dropIfExists('model_has_permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permissions');

        Schema::create('permissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();

            $table->unique(['name', 'guard_name']);
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            if (config('permission.teams')) {
                $table->uuid('team_id')->nullable();
                $table->index('team_id', 'roles_team_foreign_key_index');
            }
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();

            if (config('permission.teams')) {
                $table->unique(['team_id', 'name', 'guard_name']);
            } else {
                $table->unique(['name', 'guard_name']);
            }
        });

        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->uuid('permission_id');
            $table->string('model_type');
            $table->uuid('model_id');

            $table->index(['model_id', 'model_type'], 'model_has_permissions_model_id_model_type_index');
            if (config('permission.teams')) {
                $table->uuid('team_id')->nullable();
                $table->index('team_id', 'model_has_permissions_team_foreign_key_index');
                $table->unique(['team_id', 'permission_id', 'model_id', 'model_type'], 'model_has_permissions_team_permission_model_type_unique');
            } else {
                $table->primary(['permission_id', 'model_id', 'model_type'], 'model_has_permissions_permission_model_type_primary');
            }
        });

        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->uuid('role_id');
            $table->string('model_type');
            $table->uuid('model_id');

            $table->index(['model_id', 'model_type'], 'model_has_roles_model_id_model_type_index');
            if (config('permission.teams')) {
                $table->uuid('team_id')->nullable();
                $table->index('team_id', 'model_has_roles_team_foreign_key_index');
                $table->unique(['team_id', 'role_id', 'model_id', 'model_type'], 'model_has_roles_team_role_model_type_unique');
            } else {
                $table->primary(['role_id', 'model_id', 'model_type'], 'model_has_roles_role_model_type_primary');
            }
        });

        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->uuid('permission_id');
            $table->uuid('role_id');

            $table->primary(['permission_id', 'role_id'], 'role_has_permissions_permission_id_role_id_primary');
        });

        Schema::dropIfExists('carts');
        Schema::create('carts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('identifier')->index();
            $table->string('owner_type')->nullable();
            $table->string('owner_id')->nullable();
            $table->string('owner_scope')->default('global');
            $table->string('instance')->default('default')->index();
            $table->jsonb('items')->nullable();
            $table->jsonb('conditions')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->boolean('is_collaborative')->default(false);
            $table->uuid('owner_user_id')->nullable();
            $table->jsonb('collaborators')->nullable();
            $table->integer('max_collaborators')->default(5);
            $table->string('collaboration_mode', 20)->default('edit');
            $table->bigInteger('version')->default(1)->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->timestamp('abandoned_at')->nullable();
            $table->uuid('merged_into_id')->nullable();
            $table->timestamps();

            $table->unique(['owner_scope', 'identifier', 'instance']);
        });

        Schema::dropIfExists('conditions');
        Schema::create('conditions', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->string('owner_scope')->default('global');
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->text('description')->nullable();

            $table->string('type');
            $table->string('target');
            $table->jsonb('target_definition');
            $table->string('value');

            $table->string('operator')->nullable();
            $table->boolean('is_charge')->default(false);
            $table->boolean('is_dynamic')->default(false);
            $table->boolean('is_discount')->default(false);
            $table->boolean('is_percentage')->default(false);
            $table->string('parsed_value')->nullable();

            $table->integer('order')->default(0);
            $table->jsonb('attributes')->nullable();
            $table->jsonb('rules')->nullable();

            $table->boolean('is_global')->default(false);
            $table->boolean('is_active')->default(false);
            $table->timestampTz('deactivated_at')->nullable();

            $table->nullableUuidMorphs('owner');

            $table->timestamps();

            $table->unique(['owner_scope', 'name']);
            $table->index(['type', 'is_active']);
            $table->index(['target', 'is_active']);
            $table->index('is_charge');
            $table->index('is_discount');
            $table->index('is_percentage');
            $table->index('is_dynamic');
            $table->index('is_global');
            $table->index('order');
            $table->index('deactivated_at');
        });

        Schema::dropIfExists('cart_snapshots');
        Schema::create('cart_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('identifier');
            $table->string('instance')->default('default');

            $table->string('owner_scope', 191)->default('global');
            $table->nullableUuidMorphs('owner');

            $table->unsignedInteger('items_count')->default(0);
            $table->unsignedInteger('quantity')->default(0);
            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->unsignedBigInteger('savings')->default(0);
            $table->string('currency', 3)->default('USD');

            $table->jsonb('items')->nullable();
            $table->jsonb('conditions')->nullable();
            $table->jsonb('metadata')->nullable();

            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('checkout_started_at')->nullable();
            $table->timestamp('checkout_abandoned_at')->nullable();

            $table->boolean('is_collaborative')->default(false);
            $table->unsignedSmallInteger('collaborator_count')->default(0);

            $table->string('fraud_risk_level', 10)->nullable();
            $table->decimal('fraud_score', 5, 2)->nullable();

            $table->timestamps();

            $table->unique(['owner_scope', 'identifier', 'instance']);
            $table->index('owner_scope');
            $table->index('identifier');
            $table->index('instance');

            $table->index('last_activity_at');
            $table->index('checkout_started_at');
            $table->index('checkout_abandoned_at');
            $table->index('is_collaborative');
            $table->index('fraud_risk_level');
        });

        Schema::dropIfExists('cart_snapshot_items');
        Schema::create('cart_snapshot_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('cart_id');
            $table->string('item_id')->index();
            $table->string('name');
            $table->unsignedInteger('price');
            $table->unsignedInteger('quantity');
            $table->jsonb('attributes')->nullable();
            $table->jsonb('conditions')->nullable();
            $table->string('associated_model')->nullable();
            $table->timestamps();

            $table->index(['cart_id', 'item_id']);
            $table->index('name');
            $table->index('price');
            $table->index('quantity');
            $table->index('associated_model');
        });

        Schema::dropIfExists('cart_snapshot_conditions');
        Schema::create('cart_snapshot_conditions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('cart_id');
            $table->foreignUuid('cart_item_id')->nullable();
            $table->string('name');
            $table->string('type');
            $table->string('target');
            $table->jsonb('target_definition');
            $table->string('value');
            $table->string('operator')->nullable();
            $table->boolean('is_charge')->default(false);
            $table->boolean('is_dynamic')->default(false);
            $table->boolean('is_discount')->default(false);
            $table->boolean('is_percentage')->default(false);
            $table->boolean('is_global')->default(false);
            $table->string('parsed_value')->nullable();
            $table->jsonb('rules')->nullable();
            $table->integer('order')->default(0);
            $table->jsonb('attributes')->nullable();
            $table->string('item_id')->nullable()->index();
            $table->timestamps();

            $table->index(['cart_id', 'name']);
            $table->index('name');
            $table->index('type');
            $table->index('target');
            $table->index('order');
            $table->index('is_discount');
            $table->index('is_charge');
            $table->index('is_percentage');
            $table->index('is_dynamic');
            $table->index('is_global');
        });

        Schema::dropIfExists('cart_events');
        Schema::create('cart_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('cart_id')->index();
            $table->nullableUuidMorphs('owner');
            $table->string('event_type', 100)->index();
            $table->uuid('event_id')->unique();
            $table->jsonb('payload');
            $table->jsonb('metadata')->nullable();
            $table->unsignedBigInteger('aggregate_version');
            $table->unsignedBigInteger('stream_position');
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->index(['cart_id', 'stream_position'], 'idx_cart_events_stream');
            $table->index(['cart_id', 'aggregate_version'], 'idx_cart_events_version');
            $table->index(['event_type', 'occurred_at'], 'idx_cart_events_type_time');
        });

        Schema::dropIfExists('cart_fraud_signals');
        Schema::create('cart_fraud_signals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('cart_id')->index();
            $table->nullableUuidMorphs('owner');
            $table->string('user_id')->nullable()->index();
            $table->string('ip_address')->nullable()->index();
            $table->string('session_id')->nullable()->index();
            $table->string('signal_type')->index();
            $table->string('detector')->index();
            $table->unsignedSmallInteger('score')->index();
            $table->string('message');
            $table->jsonb('metadata')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::dropIfExists('stock_transactions');
        Schema::create('stock_transactions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('stockable');
            $table->uuid('user_id')->nullable();
            $table->integer('quantity');
            $table->enum('type', ['in', 'out']);
            $table->string('reason')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('transaction_date')->useCurrent();
            $table->timestamps();
        });

        Schema::dropIfExists('stock_reservations');
        Schema::create('stock_reservations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('stockable');
            $table->string('cart_id')->nullable()->index();
            $table->string('session_id')->nullable()->index();
            $table->integer('quantity');
            $table->timestamp('expires_at')->index();
            $table->string('reference_type')->nullable();
            $table->string('reference_id')->nullable();
            $table->timestamps();

            $table->index(['stockable_type', 'stockable_id', 'cart_id']);
        });

        Schema::dropIfExists('test_products');
        Schema::create('test_products', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        $customersTable = config('customers.database.tables.customers', 'customers');
        if (! Schema::hasTable($customersTable)) {
            Schema::create($customersTable, function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('user_id')->nullable()->index();
                $table->string('first_name');
                $table->string('last_name');
                $table->string('company')->nullable();
                $table->string('status')->default('active');
                $table->boolean('accepts_marketing')->default(false);
                $table->timestampTz('marketing_consented_at')->nullable();
                $table->timestampTz('marketing_revoked_at')->nullable();
                $table->boolean('is_guest')->default(false)->index();
                $table->nullableUuidMorphs('owner');
                $table->jsonb('metadata')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn($customersTable, 'is_guest')) {
            Schema::table($customersTable, function (Blueprint $table): void {
                $table->boolean('is_guest')->default(false)->index();
            });
        }

        if (! Schema::hasTable('tags')) {
            Schema::create('tags', function (Blueprint $table): void {
                $table->id();
                $table->jsonb('name');
                $table->jsonb('slug');
                $table->string('type')->nullable();
                $table->integer('order_column')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('taggables')) {
            Schema::create('taggables', function (Blueprint $table): void {
                $table->foreignId('tag_id');
                $table->morphs('taggable');
                $table->unique(['tag_id', 'taggable_id', 'taggable_type']);
            });
        }

        if (! Schema::hasTable('customer_groups')) {
            Schema::create('customer_groups', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('requires_approval')->default(true);
                $table->nullableUuidMorphs('owner');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('customer_group_members')) {
            Schema::create('customer_group_members', function (Blueprint $table): void {
                $table->id();
                $table->uuid('group_id');
                $table->uuid('customer_id');
                $table->string('role')->default('member');
                $table->timestamp('joined_at')->useCurrent();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('customer_segments')) {
            Schema::create('customer_segments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('slug')->unique();
                $table->string('type')->nullable();
                $table->text('description')->nullable();
                $table->jsonb('conditions')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_automatic')->default(true);
                $table->integer('priority')->default(0);
                $table->nullableUuidMorphs('owner');
                $table->jsonb('metadata')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('customer_notes')) {
            Schema::create('customer_notes', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('customer_id');
                $table->nullableUuidMorphs('owner');
                $table->text('content');
                $table->boolean('is_internal')->default(true);
                $table->boolean('is_pinned')->default(false);
                $table->nullableUuidMorphs('created_by');
                $table->jsonb('metadata')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('customer_customer_group')) {
            Schema::create('customer_customer_group', function (Blueprint $table): void {
                $table->uuid('customer_id');
                $table->uuid('customer_group_id');
                $table->primary(['customer_id', 'customer_group_id']);
            });
        }

        if (! Schema::hasTable('customer_segment_customer')) {
            Schema::create('customer_segment_customer', function (Blueprint $table): void {
                $table->uuid('customer_id');
                $table->uuid('segment_id');
                $table->timestamps();
                $table->primary(['customer_id', 'segment_id']);
            });
        }

        Schema::dropIfExists('order_notes');
        Schema::dropIfExists('order_refunds');
        Schema::dropIfExists('order_payments');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');

        Schema::create('orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('order_number')->unique();
            $table->string('invoice_number')->nullable()->unique();
            $table->string('intake_source')->nullable();
            $table->string('intake_id')->nullable();
            $table->unique(['owner_scope', 'intake_source', 'intake_id'], 'orders_intake_unique');
            $table->string('status', 50)->default('created')->index();
            $table->nullableUuidMorphs('customer');
            $table->nullableUuidMorphs('owner');
            $table->string('owner_scope', 64)->default('global');
            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('discount_total')->default(0);
            $table->unsignedBigInteger('shipping_total')->default(0);
            $table->unsignedBigInteger('tax_total')->default(0);
            $table->unsignedBigInteger('grand_total')->default(0);
            $table->unsignedBigInteger('paid_total')->default(0);
            $table->unsignedBigInteger('refunded_total')->default(0);
            $table->unsignedBigInteger('pending_refunded_total')->default(0);
            $table->string('currency', 3)->default('MYR');
            $table->text('notes')->nullable();
            $table->text('internal_notes')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamp('paid_at')->nullable()->index();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->string('cancellation_reason')->nullable();
            $table->timestampTz('payment_failed_at')->nullable();
            $table->timestampTz('held_at')->nullable();
            $table->timestampTz('flagged_at')->nullable();
            $table->timestampTz('returned_at')->nullable();
            $table->timestampTz('refunded_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['customer_type', 'customer_id', 'status']);
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->nullableUuidMorphs('owner');
            $table->nullableUuidMorphs('purchasable');
            $table->string('name');
            $table->string('sku')->nullable();
            $table->integer('quantity')->default(1);
            $table->unsignedBigInteger('unit_price')->default(0);
            $table->unsignedBigInteger('discount_amount')->default(0);
            $table->unsignedBigInteger('tax_amount')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->string('currency')->default('MYR');
            $table->string('status', 30)->default('active')->index();
            $table->timestampTz('shipped_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('returned_at')->nullable();
            $table->timestampTz('canceled_at')->nullable();
            $table->jsonb('options')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('order_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->restrictOnDelete();
            $table->nullableUuidMorphs('owner');
            $table->string('gateway', 50);
            $table->string('transaction_id')->nullable();
            $table->unsignedBigInteger('amount')->default(0);
            $table->string('currency', 3)->default('MYR');
            $table->string('status', 20)->default('pending');
            $table->text('failure_reason')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->timestampTz('refunded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('order_refunds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->restrictOnDelete();
            $table->nullableUuidMorphs('owner');
            $table->uuid('payment_id')->nullable();
            $table->string('gateway', 50);
            $table->string('transaction_id')->nullable();
            $table->string('allocation_key')->nullable();
            $table->unsignedBigInteger('amount')->default(0);
            $table->string('currency', 3)->default('MYR');
            $table->string('status', 20)->default('pending');
            $table->string('reason');
            $table->text('notes')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->timestampTz('provider_submission_started_at')->nullable();
            $table->timestamps();
        });

        Schema::create('order_notes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->nullableUuidMorphs('owner');
            $table->foreignUuid('user_id')->nullable();
            $table->text('content');
            $table->string('visibility', 20)->default('internal');
            $table->timestamps();
            $table->index(['order_id', 'created_at']);
            $table->index(['order_id', 'visibility']);
        });

        Schema::dropIfExists('checkout_sessions');

        Schema::create('checkout_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->string('cart_id')->index();
            $table->foreignUuid('customer_id')->nullable()->index();
            $table->nullableUuidMorphs('billable');
            $table->foreignUuid('order_id')->nullable()->index();
            $table->string('payment_id')->nullable()->index();

            $table->nullableUuidMorphs('owner');

            $table->string('status')->default('pending')->index();
            $table->string('current_step')->nullable();
            $table->string('error_message')->nullable();

            $table->jsonb('cart_snapshot')->nullable();
            $table->jsonb('step_states')->nullable();

            $table->jsonb('shipping_data')->nullable();
            $table->jsonb('billing_data')->nullable();

            $table->jsonb('pricing_data')->nullable();
            $table->jsonb('discount_data')->nullable();
            $table->jsonb('tax_data')->nullable();
            $table->jsonb('payment_data')->nullable();

            $table->string('payment_redirect_url', 2048)->nullable();
            $table->unsignedSmallInteger('payment_attempts')->default(0);

            $table->string('selected_shipping_method')->nullable();
            $table->string('selected_payment_gateway')->nullable();

            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('discount_total')->default(0);
            $table->unsignedBigInteger('shipping_total')->default(0);
            $table->unsignedBigInteger('tax_total')->default(0);
            $table->unsignedBigInteger('grand_total')->default(0);
            $table->string('currency', 3)->default('MYR');

            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable()->index();
            $table->timestamp('payment_failed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['customer_id', 'status']);
        });

        Schema::dropIfExists('tax_exemptions');
        Schema::dropIfExists('tax_rates');
        Schema::dropIfExists('tax_classes');
        Schema::dropIfExists('tax_zone_areas');
        Schema::dropIfExists('tax_zones');

        (require __DIR__ . '/../../packages/tax/database/migrations/2001_05_01_000001_create_tax_zones_table.php')->up();
        (require __DIR__ . '/../../packages/tax/database/migrations/2001_05_01_000002_create_tax_classes_table.php')->up();
        (require __DIR__ . '/../../packages/tax/database/migrations/2001_05_01_000003_create_tax_rates_table.php')->up();
        (require __DIR__ . '/../../packages/tax/database/migrations/2001_05_01_000004_create_tax_exemptions_table.php')->up();

        Schema::create('test_models', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });

        Schema::create('test_owners', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });
    }
}
