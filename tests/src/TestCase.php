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

        // Reset any leaked static unguarded state from a previous test so every
        // test starts at the framework default (guarded). Individual tests that
        // need unguarded mass assignment must opt in via Model::unguard().
        Model::reguard();

        Factory::guessFactoryNamesUsing(function (string $modelName) {
            return Str::replace('Models', 'Database\\Factories', $modelName) . 'Factory';
        });

        // Start session for Livewire/Filament tests
        $this->app['session']->start();

        // Share an empty error bag so Blade always receives the expected variable
        $this->app['view']->share('errors', tap(new ViewErrorBag, static function (ViewErrorBag $bag): void {
            $bag->put('default', new MessageBag);
        }));

        $this->setUpDatabase();

        $this->bindDefaultOwnerResolver();

        // Most unit tests intentionally do not boot Orders event integrations.
        // Register the same feature modules as the production provider so
        // domain contracts are available without enabling those listeners.
        $catalog = OrdersFeatureCatalog::load(__DIR__ . '/../../packages/orders', 'AIArmada\\Orders');
        foreach (array_keys($catalog['features']) as $feature) {
            $module = $this->app->make('AIArmada\\Orders\\Features\\' . $feature . '\\FeatureModule');
            if (! $module instanceof OrdersFeatureModule) {
                throw new LogicException('Invalid Orders feature module: ' . $feature);
            }
            $module->register($this->app);
        }

        $this->app->bind(OrderDocumentRenderer::class, SpatieOrderDocumentRenderer::class);

        // Enforce deterministic CHIP owner-scoping defaults for tests.
        // Some environments may have CHIP_OWNER_* env vars set, which would otherwise change behavior.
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
        // Setup the test environment
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('app.env', 'testing');
        $app['config']->set('app.url', 'http://localhost');
        $app['config']->set('database.default', 'testing');

        // Remove empty schema dump that would trigger loadSchemaState() to drop the
        // migrations table before running migrations, causing "no such table" errors.
        $schemaFile = $app->databasePath('schema/testing-schema.sql');
        if (file_exists($schemaFile) && filesize($schemaFile) <= 5) {
            @unlink($schemaFile);
        }

        // Set USD currency for consistent test formatting
        $app['config']->set('cart.money.default_currency', 'USD');

        // Pin registration mode so suites never inherit ambient env values
        $app['config']->set('affiliates.registration.approval_mode', 'admin');

        // Use in-memory SQLite for testing
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        // Configure Spatie Activitylog
        $app['config']->set('activitylog.default_auth_driver', null);
        $app['config']->set('activitylog.enabled', false);

        // Configure session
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

        // Configure cache
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.array', [
            'driver' => 'array',
            'serialize' => false,
        ]);

        // Configure cart cache to use array driver in tests (avoid Redis connection issues in CI)
        $app['config']->set('cart.cache.store', 'array');

        // Configure Spatie Laravel Data settings for testing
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

        // Configure cart settings for testing
        $app['config']->set('cart.storage', 'database');
        $app['config']->set('cart.database.connection', 'testing');
        $app['config']->set('cart.database.table', 'carts');
        $app['config']->set('cart.events', true);

        // Configure docs settings for testing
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
        // Configure CHIP settings for testing
        $app['config']->set('chip.collect.api_key', 'test_secret_key');
        $app['config']->set('chip.collect.brand_id', 'test_brand_id');
        $app['config']->set('chip.environment', 'sandbox');
        $app['config']->set('chip.send.api_key', 'test_api_key');
        $app['config']->set('chip.send.api_secret', 'test_send_secret');
        $app['config']->set('chip.collect.public_key', 'test_public_key');

        // Ownership defaults — enable owner mode in tests for packages
        // that had their config default changed to false.
        // Individual test files can override as needed.
        $app['config']->set('orders.owner.enabled', true);
        $app['config']->set('orders.owner.include_global', false);
        $app['config']->set('products.features.owner.enabled', true);
        $app['config']->set('products.features.owner.include_global', false);
        $app['config']->set('events.features.owner.enabled', true);
        $app['config']->set('events.features.owner.include_global', false);
        $app['config']->set('events.features.owner.auto_assign_on_create', true);
        $app['config']->set('engagement.owner.enabled', true);
        $app['config']->set('engagement.owner.include_global', false);
        $app['config']->set('engagement.owner.auto_assign_on_create', true);
        $app['config']->set('growth.features.owner.enabled', true);
        $app['config']->set('growth.features.owner.include_global', false);
        $app['config']->set('promotions.features.owner.enabled', true);
        $app['config']->set('rewards.owner.enabled', true);
        $app['config']->set('rewards.owner.include_global', false);
        $app['config']->set('rewards.owner.auto_assign_on_create', true);
        $app['config']->set('rewards.outcomes', ['contribution', 'attendance', 'referral', 'registration', 'person_follow', 'org_follow', 'series_follow', 'reference_follow', 'saved_search', 'saved_item', 'rsvp']);
        $app['config']->set('rewards.moderated_outcomes', ['contribution']);
        $app['config']->set('rewards.recipient_types', ['user']);
        $app['config']->set('rewards.payouts.methods', ['manual']);
        $app['config']->set('promotions.features.owner.include_global', false);
        $app['config']->set('signals.owner.enabled', true);
        $app['config']->set('signals.owner.include_global', false);
        $app['config']->set('cashier-chip.features.owner.enabled', true);
        $app['config']->set('cashier-chip.features.owner.include_global', false);
        $app['config']->set('customers.features.owner.enabled', true);
        $app['config']->set('customers.features.owner.include_global', false);
        $app['config']->set('chip.owner.enabled', false);
        $app['config']->set('chip.owner.include_global', false);
        $app['config']->set('chip.owner.auto_assign_on_create', true);

        // Configure communications settings for testing
        $app['config']->set('communications.features.owner.enabled', true);
        $app['config']->set('communications.features.owner.include_global', false);
        $app['config']->set('communications.features.owner.auto_assign_on_create', true);
        $app['config']->set('communications.features.native_capture', true);
        $app['config']->set('communications.cache.idempotency_store', 'array');

        // Configure filament-communications for testing
        $app['config']->set('filament-communications.navigation.group', 'Communications');

        // Configure JNT settings for testing
        $app['config']->set('jnt.environment', 'testing');
        $app['config']->set('jnt.api_account', '640826271705595946'); // J&T official testing account
        $app['config']->set('jnt.private_key', '8e88c8477d4e4939859c560192fcafbc'); // J&T official testing key
        $app['config']->set('jnt.customer_code', 'test_customer_code');
        $app['config']->set('jnt.password', 'test_password');

        // Configure filament-chip settings for testing
        $app['config']->set('filament-chip.navigation.group', 'CHIP Operations');
        $app['config']->set('filament-chip.navigation.badge_color', 'primary');
        $app['config']->set('filament-chip.polling_interval', '45s');

        // Configure vouchers settings for testing
        $app['config']->set('vouchers.redemption', [
            'manual_requires_flag' => true,
            'manual_channel' => 'manual',
        ]);

        // Pin stacking mode so suites never inherit ambient env values
        // (VOUCHERS_STACKING_MODE from a local .env would otherwise change behavior).
        $app['config']->set('vouchers.stacking.mode', 'sequential');

        // Configure affiliate-network settings for testing
        $app['config']->set('affiliate-network.owner.enabled', false);
        $app['config']->set('affiliate-network.owner.include_global', false);
        $app['config']->set('affiliate-network.owner.auto_assign_on_create', true);
        $app['config']->set('affiliate-network.database.table_prefix', 'affiliate_network_');

        // Pin the default take-rate so suites never inherit ambient env values
        // (AFFILIATE_NETWORK_FEE_BP from a local .env would otherwise change behavior).
        $app['config']->set('affiliate-network.fees.default_bp', 0);
        // Configure moderation settings for testing
        $app['config']->set('moderation.owner.enabled', true);

        // Configure links settings for testing
        $app['config']->set('links.owner.enabled', true);
        $app['config']->set('links.owner.include_global', false);
        $app['config']->set('links.owner.auto_assign_on_create', true);

        // Configure references settings for testing
        // Configure seating owner scoping for testing
        $app['config']->set('seating.owner.enabled', true);
        $app['config']->set('seating.owner.include_global', false);
        $app['config']->set('seating.owner.auto_assign_on_create', true);

        // Events integrations — these fail when class_exists() evaluates before the service provider loads
        $app['config']->set('events.integrations.order_model', Order::class);
        $app['config']->set('events.integrations.order_item_model', OrderItem::class);
        $app['config']->set('events.sync.classifications_to_facets', true);
        $app['config']->set('events.sync.audiences_to_facets', true);
        // Docs config — not merged by provider when config is cached
        $app['config']->set('docs.database.table_prefix', '');
        $app['config']->set('docs.database.tables.doc_templates', 'doc_templates');
        $app['config']->set('docs.database.tables.docs', 'docs');
        // Spatie data config — not merged by provider when config is cached
        $app['config']->set('data.validation_strategy', ValidationStrategy::OnlyRequests->value);
        // Customers config — not merged by provider when config is cached
        $app['config']->set('customers.database.tables.customers', 'customers');
        // Ticketing config — not merged by provider when config is cached
        $app['config']->set('ticketing.defaults.pass_no_prefix', 'PASS-');
        $app['config']->set('ticketing.database.tables.passes', 'ticket_passes');
        $app['config']->set('ticketing.database.tables.pass_holders', 'ticket_pass_holders');
        $app['config']->set('ticketing.database.tables.pass_transfers', 'ticket_pass_transfers');

        // Configure Spatie Permission settings for testing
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

        // Configure authz settings for testing
        $app['config']->set('authz.guards', ['web', 'admin']);
        $app['config']->set('authz.super_admin_role', 'Super Admin');

        // Configure Spatie Media Library for testing
        $app['config']->set('media-library.media_model', Media::class);
        $app['config']->set('media-library.disk_name', 'public');

        // Configure engagement settings for testing
        $app['config']->set('engagement.database.table_prefix', 'engagement_');

        // Configure auth to use our test User model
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
        // Media table for Spatie Media Library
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
            $table->json('manipulations');
            $table->json('custom_properties');
            $table->json('generated_conversions');
            $table->json('responsive_images');
            $table->unsignedInteger('order_column')->nullable()->index();
            $table->nullableTimestamps();
        });

        // Users table for permission tests
        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });

        // Laravel database notifications (notification-channel writes in tests)
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->uuidMorphs('notifiable');
            $table->json('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        // Spatie Permission tables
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

        // Cart tables
        Schema::dropIfExists('carts');
        Schema::create('carts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('identifier')->index();
            $table->string('owner_type')->nullable();
            $table->string('owner_id')->nullable();
            $table->string('owner_scope')->default('global');
            $table->string('instance')->default('default')->index();
            $table->json('items')->nullable();
            $table->json('conditions')->nullable();
            $table->json('metadata')->nullable();
            $table->boolean('is_collaborative')->default(false);
            $table->uuid('owner_user_id')->nullable();
            $table->json('collaborators')->nullable();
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

        // Cart conditions table (used by global-condition listeners and cart rules)
        Schema::dropIfExists('conditions');
        Schema::create('conditions', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->string('owner_scope')->default('global');
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->text('description')->nullable();

            $table->string('type');
            $table->string('target');
            $table->json('target_definition');
            $table->string('value');

            $table->string('operator')->nullable();
            $table->boolean('is_charge')->default(false);
            $table->boolean('is_dynamic')->default(false);
            $table->boolean('is_discount')->default(false);
            $table->boolean('is_percentage')->default(false);
            $table->string('parsed_value')->nullable();

            $table->integer('order')->default(0);
            $table->json('attributes')->nullable();
            $table->json('rules')->nullable();

            $table->boolean('is_global')->default(false);
            $table->boolean('is_active')->default(false);
            $table->timestampTz('deactivated_at')->nullable();

            // Owner scoping columns (nullable = global-only)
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

        // Filament cart snapshots table (read models + synchronizers)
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

            $table->json('items')->nullable();
            $table->json('conditions')->nullable();
            $table->json('metadata')->nullable();

            // AI/Analytics - Abandonment Tracking
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('checkout_started_at')->nullable();
            $table->timestamp('checkout_abandoned_at')->nullable();

            // Collaborative Cart Support
            $table->boolean('is_collaborative')->default(false);
            $table->unsignedSmallInteger('collaborator_count')->default(0);

            // Fraud Detection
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
            $table->json('attributes')->nullable();
            $table->json('conditions')->nullable();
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
            $table->json('target_definition');
            $table->string('value');
            $table->string('operator')->nullable();
            $table->boolean('is_charge')->default(false);
            $table->boolean('is_dynamic')->default(false);
            $table->boolean('is_discount')->default(false);
            $table->boolean('is_percentage')->default(false);
            $table->boolean('is_global')->default(false);
            $table->string('parsed_value')->nullable();
            $table->json('rules')->nullable();
            $table->integer('order')->default(0);
            $table->json('attributes')->nullable();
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

        // Cart event sourcing table
        Schema::dropIfExists('cart_events');
        Schema::create('cart_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('cart_id')->index();
            $table->nullableUuidMorphs('owner');
            $table->string('event_type', 100)->index();
            $table->uuid('event_id')->unique();
            $table->json('payload');
            $table->json('metadata')->nullable();
            $table->unsignedBigInteger('aggregate_version');
            $table->unsignedBigInteger('stream_position');
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->index(['cart_id', 'stream_position'], 'idx_cart_events_stream');
            $table->index(['cart_id', 'aggregate_version'], 'idx_cart_events_version');
            $table->index(['event_type', 'occurred_at'], 'idx_cart_events_type_time');
        });

        // Cart fraud signals table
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
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });

        // Stock tables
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

        // Stock reservations table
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

        // Test support table for stock testing
        Schema::dropIfExists('test_products');
        Schema::create('test_products', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        // =========================================================================
        // PRODUCTS PACKAGE TABLES
        // =========================================================================
        Schema::dropIfExists('product_attribute_group_attribute_set');
        Schema::dropIfExists('product_attribute_attribute_set');
        Schema::dropIfExists('product_attribute_attribute_group');
        Schema::dropIfExists('product_attribute_values');
        Schema::dropIfExists('product_attributes');
        Schema::dropIfExists('product_attribute_sets');
        Schema::dropIfExists('product_attribute_groups');
        Schema::dropIfExists('collection_product');
        Schema::dropIfExists('category_product');
        Schema::dropIfExists('product_variant_options');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('product_option_values');
        Schema::dropIfExists('product_options');
        Schema::dropIfExists('product_collections');
        Schema::dropIfExists('product_categories');
        Schema::dropIfExists('products');
        Schema::dropIfExists('product_components');

        Schema::create('products', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->text('short_description')->nullable();
            $table->string('sku')->nullable();
            $table->string('barcode')->nullable();
            $table->string('type')->default('simple');
            $table->string('status')->default('draft');
            $table->string('visibility')->default('catalog_search');
            $table->unsignedBigInteger('price')->default(0);
            $table->string('price_mode')->default('fixed');
            $table->unsignedInteger('discount_basis_points')->default(0);
            $table->unsignedBigInteger('compare_price')->nullable();
            $table->unsignedBigInteger('cost')->nullable();
            $table->string('currency', 3)->default('MYR');
            $table->decimal('weight', 10, 2)->nullable();
            $table->decimal('length', 10, 2)->nullable();
            $table->decimal('width', 10, 2)->nullable();
            $table->decimal('height', 10, 2)->nullable();
            $table->string('weight_unit', 10)->default('kg');
            $table->string('dimension_unit', 10)->default('cm');
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_taxable')->default(true);
            $table->boolean('requires_shipping')->default(true);
            $table->boolean('supports_variants')->default(false);
            $table->boolean('tracks_inventory')->default(true);
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->string('tax_class')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('product_components', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->foreignUuid('product_id');
            $table->foreignUuid('parent_variant_id')->nullable();
            $table->foreignUuid('component_product_id')->nullable();
            $table->string('buyable_type')->nullable();
            $table->string('buyable_id')->nullable();
            $table->foreignUuid('variant_id')->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('position')->default(0);
            $table->unsignedBigInteger('unit_price')->nullable();
            $table->json('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['product_id', 'position']);
            $table->index('component_product_id');
            $table->index('variant_id');
            $table->index(['product_id', 'parent_variant_id']);
            $table->index(['buyable_type', 'buyable_id']);
            $table->unique(['product_id', 'parent_variant_id', 'buyable_type', 'buyable_id'], 'product_components_parent_buyable_unique');
            $table->unique(
                ['product_id', 'parent_variant_id', 'component_product_id', 'variant_id'],
                'product_components_parent_component_variant_unique',
            );
        });

        Schema::create('product_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->uuid('parent_id')->nullable();
            $table->integer('position')->default(0);
            $table->boolean('is_visible')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->string('status')->default('active');
            $table->string('visibility')->default('catalog');
            $table->timestampTz('hidden_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['is_visible', 'position']);
        });

        Schema::create('product_collections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('type')->default('manual');
            $table->json('conditions')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_visible')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->string('status')->default('active');
            $table->string('visibility')->default('catalog');
            $table->timestampTz('hidden_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('unpublished_at')->nullable();
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('product_options', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->uuid('product_id');
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->integer('position')->default(0);
            $table->string('visibility')->default('visible');
            $table->timestampTz('hidden_at')->nullable();
            $table->timestamps();

            $table->index(['product_id', 'position']);
            $table->index('visibility');
        });

        Schema::create('product_option_values', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->uuid('option_id');
            $table->string('name');
            $table->unsignedInteger('position')->default(0);
            $table->string('swatch_color', 7)->nullable();
            $table->string('swatch_image')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->uuid('product_id');
            $table->string('name')->nullable();
            $table->string('sku')->nullable()->index();
            $table->string('barcode')->nullable();
            $table->unsignedBigInteger('price')->nullable();
            $table->string('price_mode')->nullable();
            $table->unsignedInteger('discount_basis_points')->nullable();
            $table->unsignedBigInteger('cost')->nullable();
            $table->unsignedBigInteger('compare_price')->nullable();
            $table->integer('stock_quantity')->default(0);
            $table->boolean('is_enabled')->default(true);
            $table->timestampTz('deactivated_at')->nullable();
            $table->boolean('is_default')->default(false);

            $table->index('deactivated_at');
            $table->decimal('weight', 10, 2)->nullable();
            $table->decimal('length', 10, 2)->nullable();
            $table->decimal('width', 10, 2)->nullable();
            $table->decimal('height', 10, 2)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('category_product', function (Blueprint $table): void {
            $table->uuid('category_id');
            $table->uuid('product_id');
            $table->integer('position')->default(0);
            $table->timestamps();
            $table->primary(['category_id', 'product_id']);
        });

        Schema::create('collection_product', function (Blueprint $table): void {
            $table->uuid('collection_id');
            $table->uuid('product_id');
            $table->integer('position')->default(0);
            $table->timestamps();
            $table->primary(['collection_id', 'product_id']);
        });

        Schema::create('product_variant_options', function (Blueprint $table): void {
            $table->uuid('variant_id');
            $table->uuid('option_value_id');
            $table->primary(['variant_id', 'option_value_id']);
        });

        // Attribute tables
        Schema::create('product_attribute_groups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('code');
            $table->text('description')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_visible')->default(true);
            $table->string('visibility')->default('visible');
            $table->timestampTz('hidden_at')->nullable();
            $table->timestamps();
            $table->index('visibility');
        });

        Schema::create('product_attributes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('code');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type')->default('text');
            $table->json('validation')->nullable();
            $table->json('options')->nullable();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_filterable')->default(false);
            $table->boolean('is_searchable')->default(false);
            $table->boolean('is_comparable')->default(false);
            $table->boolean('is_visible_on_front')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->string('suffix')->nullable();
            $table->string('placeholder')->nullable();
            $table->string('help_text')->nullable();
            $table->text('default_value')->nullable();
            $table->timestamps();
        });

        Schema::create('product_attribute_values', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->foreignUuid('attribute_id');
            $table->uuidMorphs('attributable');
            $table->text('value')->nullable();
            $table->string('locale', 10)->nullable();
            $table->timestamps();
        });

        Schema::create('product_attribute_sets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('code');
            $table->text('description')->nullable();
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        // Attribute pivot tables
        Schema::create('product_attribute_attribute_group', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('attribute_id');
            $table->uuid('attribute_group_id');
            $table->integer('position')->default(0);
            $table->timestamps();
            $table->unique(['attribute_id', 'attribute_group_id']);
        });

        Schema::create('product_attribute_attribute_set', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('attribute_id');
            $table->uuid('attribute_set_id');
            $table->integer('position')->default(0);
            $table->timestamps();
            $table->unique(['attribute_id', 'attribute_set_id']);
        });

        Schema::create('product_attribute_group_attribute_set', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('attribute_group_id');
            $table->uuid('attribute_set_id');
            $table->integer('position')->default(0);
            $table->timestamps();
            $table->unique(['attribute_group_id', 'attribute_set_id'], 'group_set_unique');
        });

        // =========================================================================
        // CUSTOMERS PACKAGE TABLES
        // =========================================================================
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
                $table->json('metadata')->nullable();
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
                $table->json('name');
                $table->json('slug');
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
                $table->json('conditions')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_automatic')->default(true);
                $table->integer('priority')->default(0);
                $table->nullableUuidMorphs('owner');
                $table->json('metadata')->nullable();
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
                $table->json('metadata')->nullable();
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

        // =========================================================================
        // ORDERS PACKAGE TABLES
        // =========================================================================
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
            $table->unique(['owner_type', 'owner_id', 'intake_source', 'intake_id'], 'orders_intake_unique');
            $table->string('status', 50)->default('created')->index();
            $table->nullableUuidMorphs('customer');
            $table->nullableUuidMorphs('owner');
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
            $table->json('metadata')->nullable();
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
            $table->integer('unit_price')->default(0);
            $table->integer('discount_amount')->default(0);
            $table->integer('tax_amount')->default(0);
            $table->integer('total')->default(0);
            $table->string('currency')->default('MYR');
            $table->string('status', 30)->default('active')->index();
            $table->timestampTz('shipped_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('returned_at')->nullable();
            $table->timestampTz('canceled_at')->nullable();
            $table->json('options')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('order_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->restrictOnDelete();
            $table->nullableUuidMorphs('owner');
            $table->string('gateway', 50);
            $table->string('transaction_id')->nullable();
            $table->integer('amount')->default(0);
            $table->string('currency', 3)->default('MYR');
            $table->string('status', 20)->default('pending');
            $table->text('failure_reason')->nullable();
            $table->json('metadata')->nullable();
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
            $table->integer('amount')->default(0);
            $table->string('currency', 3)->default('MYR');
            $table->string('status', 20)->default('pending');
            $table->string('reason');
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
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

        // =========================================================================
        // CHECKOUT PACKAGE TABLES
        // =========================================================================
        Schema::dropIfExists('checkout_sessions');

        Schema::create('checkout_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            // References
            $table->string('cart_id')->index();
            $table->foreignUuid('customer_id')->nullable()->index();
            $table->nullableUuidMorphs('billable');
            $table->foreignUuid('order_id')->nullable()->index();
            $table->string('payment_id')->nullable()->index();

            // Multi-tenancy
            $table->nullableUuidMorphs('owner');

            // Status tracking
            $table->string('status')->default('pending')->index();
            $table->string('current_step')->nullable();
            $table->string('error_message')->nullable();

            // Cart snapshot
            $table->json('cart_snapshot')->nullable();
            $table->json('step_states')->nullable();

            // Address data
            $table->json('shipping_data')->nullable();
            $table->json('billing_data')->nullable();

            // Calculation data
            $table->json('pricing_data')->nullable();
            $table->json('discount_data')->nullable();
            $table->json('tax_data')->nullable();
            $table->json('payment_data')->nullable();

            // Payment handling
            $table->string('payment_redirect_url', 2048)->nullable();
            $table->unsignedSmallInteger('payment_attempts')->default(0);

            // Selected options
            $table->string('selected_shipping_method')->nullable();
            $table->string('selected_payment_gateway')->nullable();

            // Totals (stored in smallest currency unit, e.g., cents)
            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('discount_total')->default(0);
            $table->unsignedBigInteger('shipping_total')->default(0);
            $table->unsignedBigInteger('tax_total')->default(0);
            $table->unsignedBigInteger('grand_total')->default(0);
            $table->string('currency', 3)->default('MYR');

            // Timestamps
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable()->index();
            $table->timestamp('payment_failed_at')->nullable();
            $table->timestamps();

            // Indexes for common queries
            $table->index(['status', 'created_at']);
            $table->index(['customer_id', 'status']);
        });

        // =========================================================================
        // PRICING PACKAGE TABLES
        // =========================================================================
        // Note: promotions table is now loaded via migration in defineDatabaseMigrations()
        Schema::dropIfExists('price_tiers');
        Schema::dropIfExists('prices');
        Schema::dropIfExists('price_lists');

        Schema::create('price_lists', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('currency')->default('MYR');
            $table->uuid('customer_id')->nullable();
            $table->uuid('segment_id')->nullable();
            $table->integer('priority')->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('prices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('price_list_id');
            $table->nullableMorphs('owner');
            $table->uuidMorphs('priceable');
            $table->integer('amount')->default(0);
            $table->integer('compare_amount')->nullable();
            $table->string('currency')->default('MYR');
            $table->integer('min_quantity')->default(1);
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
            $table->unique(['price_list_id', 'priceable_type', 'priceable_id', 'min_quantity'], 'prices_unique_per_quantity');
        });

        Schema::create('price_tiers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('price_list_id')->nullable();
            $table->nullableMorphs('owner');
            $table->uuidMorphs('tierable');
            $table->integer('min_quantity')->default(1);
            $table->integer('max_quantity')->nullable();
            $table->integer('amount')->default(0);
            $table->string('discount_type')->nullable();
            $table->integer('discount_value')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('currency')->default('MYR');
            $table->timestamps();
        });

        // Note: promotions and promotionables tables are now loaded via migration

        // =========================================================================
        // TAX PACKAGE TABLES
        // =========================================================================
        Schema::dropIfExists('tax_exemptions');
        Schema::dropIfExists('tax_rates');
        Schema::dropIfExists('tax_classes');
        Schema::dropIfExists('tax_zones');

        Schema::create('tax_zones', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('code')->unique();
            $table->text('description')->nullable();
            $table->string('type')->default('country');
            $table->json('countries')->nullable();
            $table->json('states')->nullable();
            $table->json('postcodes')->nullable();
            $table->integer('priority')->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('tax_classes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->integer('position')->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('tax_rates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('zone_id');
            $table->nullableUuidMorphs('owner');
            $table->string('tax_class')->default('standard');
            $table->string('name');
            $table->integer('rate')->default(0);
            $table->integer('priority')->default(0);
            $table->boolean('is_compound')->default(false);
            $table->boolean('is_shipping')->default(true);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('tax_exemptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->uuidMorphs('exemptable');
            $table->foreignUuid('tax_zone_id')->nullable();
            $table->string('reason');
            $table->string('certificate_number')->nullable();
            $table->string('document_path')->nullable();
            $table->string('status')->default('pending');
            $table->text('rejection_reason')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->uuid('verified_by')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        // Test tables for addressing package tests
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
