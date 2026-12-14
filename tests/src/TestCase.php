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
use AIArmada\Commerce\Tests\Support\LazyDefaultOwnerResolver;
use AIArmada\Commerce\Tests\Support\RefreshPostgresDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContextTeamResolver;
use AIArmada\CommerceSupport\SupportServiceProvider;
use AIArmada\Communications\CommunicationsServiceProvider;
use AIArmada\Contacting\ContactingServiceProvider;
use AIArmada\Customers\CustomersServiceProvider;
use AIArmada\Docs\DocsServiceProvider;
use AIArmada\Docs\Numbering\Strategies\DefaultNumberStrategy;
use AIArmada\Engagement\EngagementServiceProvider;
use AIArmada\Events\EventsServiceProvider;
use AIArmada\Growth\GrowthServiceProvider;
use AIArmada\Jnt\JntServiceProvider;
use AIArmada\Links\LinksServiceProvider;
use AIArmada\Moderation\ModerationServiceProvider;
use AIArmada\Orders\Drivers\SpatieOrderDocumentRenderer;
use AIArmada\Orders\Features\Documents\FeatureServiceProvider;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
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
use DateInterval;
use DateTimeInterface;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\EventServiceProvider;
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
    use RefreshPostgresDatabase;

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

        $this->bindDefaultOwnerResolver();

        $this->registerOrdersFeatures();

        config()->set('chip.owner.enabled', false);
        config()->set('chip.owner.include_global', false);
        config()->set('chip.owner.auto_assign_on_create', true);
    }

    protected function registerOrdersFeatures(): void
    {
        $this->app->register(FeatureServiceProvider::class);
        $this->app->register(\AIArmada\Orders\Features\Lifecycle\FeatureServiceProvider::class);
        $this->app->register(\AIArmada\Orders\Features\Outbox\FeatureServiceProvider::class);
        $this->app->register(\AIArmada\Orders\Features\Payments\FeatureServiceProvider::class);

        $this->app['view']->addNamespace('orders', __DIR__ . '/../../packages/orders/resources/views');
        $this->app->bind(OrderDocumentRenderer::class, SpatieOrderDocumentRenderer::class);
    }

    private function bindDefaultOwnerResolver(): void
    {
        app()->instance(OwnerResolverInterface::class, new LazyDefaultOwnerResolver);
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
            HashServiceProvider::class,
            CacheServiceProvider::class,
            DatabaseServiceProvider::class,
            TranslationServiceProvider::class,
            ValidationServiceProvider::class,
            LivewireServiceProvider::class,
            CartServiceProvider::class,
            CheckoutServiceProvider::class,
            ChipServiceProvider::class,
            JntServiceProvider::class,
            DocsServiceProvider::class,
            EventsServiceProvider::class,
            EngagementServiceProvider::class,
            SignalsServiceProvider::class,
            GrowthServiceProvider::class,
            ContactingServiceProvider::class,
            CustomersServiceProvider::class,
            VoucherServiceProvider::class,
            PermissionServiceProvider::class,
            SluggableServiceProvider::class,
            AuthzServiceProvider::class,
            AddressingServiceProvider::class,
            AffiliatesServiceProvider::class,
            AffiliateNetworkServiceProvider::class,
            ShippingServiceProvider::class,
            ProductsServiceProvider::class,
            SeatingServiceProvider::class,
            CommunicationsServiceProvider::class,
            ModerationServiceProvider::class,
            ReferencesServiceProvider::class,
            RewardsServiceProvider::class,
            LinksServiceProvider::class,
            TicketingServiceProvider::class,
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

        $app['config']->set('database.connections.testing', $this->postgresConfiguration());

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

        $providers = $this->getPackageProviders($app);
        $app['config']->set(
            'affiliate-network.integrations.affiliates.enabled',
            in_array(AffiliatesServiceProvider::class, $providers, true)
            && in_array(AffiliateNetworkServiceProvider::class, $providers, true)
        );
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

        $this->defineFixtureMigrations();
    }

    protected function defineFixtureMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/fixtures/users');
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/fixtures/permissions');
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/fixtures/products');
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/fixtures/commerce');
    }

    protected function resetUuidTestOwners(): void
    {
        Schema::dropIfExists('test_owners');
        Schema::create('test_owners', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });
    }
}
