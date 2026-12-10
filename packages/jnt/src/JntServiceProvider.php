<?php

declare(strict_types=1);

namespace AIArmada\Jnt;

use AIArmada\Cart\Conditions\ConditionProviderRegistry;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Jnt\Contracts\CarrierTransportFactory;
use AIArmada\Jnt\Contracts\TrackingReader;
use AIArmada\Jnt\Contracts\WaybillWriter;
use AIArmada\Jnt\Drivers\HttpCarrierTransportFactory;
use AIArmada\Jnt\Drivers\JntShippingDriver;
use AIArmada\Jnt\Drivers\LocalWaybillWriter;
use AIArmada\Jnt\EntryPoints\Cart\JntShippingCalculator;
use AIArmada\Jnt\EntryPoints\Commands\Health\HealthCheckCommand;
use AIArmada\Jnt\EntryPoints\Commands\Orders\OrderCancelCommand;
use AIArmada\Jnt\EntryPoints\Commands\Orders\OrderCreateCommand;
use AIArmada\Jnt\EntryPoints\Commands\Orders\OrderPrintCommand;
use AIArmada\Jnt\EntryPoints\Commands\Tracking\OrderTrackCommand;
use AIArmada\Jnt\Features\Tracking\Api\TrackingPollCache;
use AIArmada\Jnt\Platform\ExtensionRegistry;
use AIArmada\Jnt\Platform\FeatureCatalog;
use AIArmada\Jnt\Platform\FeatureModule;
use AIArmada\Jnt\Services\JntExpressService;
use AIArmada\Shipping\ShippingManager;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Spatie\WebhookClient\WebhookClientServiceProvider;

class JntServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('jnt')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommands([
                HealthCheckCommand::class,
                OrderCreateCommand::class,
                OrderTrackCommand::class,
                OrderCancelCommand::class,
                OrderPrintCommand::class,
            ]);
    }

    public function registeringPackage(): void
    {
        $catalog = FeatureCatalog::load(dirname(__DIR__), __NAMESPACE__);
        $this->app->singleton(ExtensionRegistry::class, fn (Application $app): ExtensionRegistry => new ExtensionRegistry($app, $catalog['extensions']));

        foreach (array_keys($catalog['features']) as $name) {
            $module = $this->app->make(__NAMESPACE__ . '\\Features\\' . $name . '\\FeatureModule');

            if ($module instanceof FeatureModule) {
                $module->register($this->app);
            }
        }

        $this->registerSpatieWebhookClient();
        $this->registerServices();
        $this->registerOptionalIntegrations();
    }

    protected function registerSpatieWebhookClient(): void
    {
        if (! class_exists(WebhookClientServiceProvider::class)) {
            return;
        }

        if (method_exists($this->app, 'getProvider') && $this->app->getProvider(WebhookClientServiceProvider::class) instanceof WebhookClientServiceProvider) {
            return;
        }

        $this->app->register(WebhookClientServiceProvider::class);
    }

    public function bootingPackage(): void
    {
        foreach (array_keys(FeatureCatalog::load(dirname(__DIR__), __NAMESPACE__)['features']) as $name) {
            $module = $this->app->make(__NAMESPACE__ . '\\Features\\' . $name . '\\FeatureModule');

            if ($module instanceof FeatureModule) {
                $module->boot($this->app);
            }
        }

        $this->loadRoutesFrom(__DIR__ . '/Features/Tracking/Routes/webhooks.php');
        $this->loadRoutesFrom(__DIR__ . '/Features/Waybills/Routes/web.php');
        $this->assertOwnerResolverConfigured();
        $this->registerCartConditionProvider();
        $this->registerShippingDriver();
    }

    protected function assertOwnerResolverConfigured(): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('jnt.owner')->enabled) {
            return;
        }

        if (! $this->app->bound(OwnerResolverInterface::class)) {
            return;
        }

        if ($this->app->make(OwnerResolverInterface::class) instanceof NullOwnerResolver) {
            throw new RuntimeException('jnt.owner.enabled requires a real OwnerResolverInterface binding; NullOwnerResolver cannot scope tenants.');
        }
    }

    protected function registerServices(): void
    {
        $this->app->bind(CarrierTransportFactory::class, HttpCarrierTransportFactory::class);
        $this->app->bind(JntExpressService::class, function (Application $app): JntExpressService {
            $config = $app->make('config')->get('jnt');

            return new JntExpressService(
                transportFactory: $app->make(CarrierTransportFactory::class),
                customerCode: $config['customer_code'] ?? null,
                password: $config['password'] ?? null,
                config: $config,
                pollCache: $app->make(TrackingPollCache::class),
            );
        });

        $this->app->alias(JntExpressService::class, 'jnt-express');

        $this->app->bind(WaybillWriter::class, LocalWaybillWriter::class);
    }

    protected function registerOptionalIntegrations(): void
    {
        if (class_exists('AIArmada\\Cart\\CartManager')) {
            $this->app->singleton(
                JntShippingCalculator::class,
                fn (): JntShippingCalculator => new JntShippingCalculator
            );

        }

        if (class_exists(ShippingManager::class)) {
            $this->app->bind(
                JntShippingDriver::class,
                fn (Application $app): JntShippingDriver => new JntShippingDriver(
                    $app->make(JntExpressService::class),
                    $app->make(TrackingReader::class),
                )
            );
        }
    }

    protected function registerCartConditionProvider(): void
    {
        if (! class_exists(ConditionProviderRegistry::class)) {
            return;
        }

        if (! class_exists('AIArmada\\Cart\\CartManager')) {
            return;
        }

        $this->app->make(ConditionProviderRegistry::class)
            ->register(JntShippingCalculator::class);
    }

    protected function registerShippingDriver(): void
    {
        if (! class_exists(ShippingManager::class)) {
            return;
        }

        /** @var ShippingManager $shippingManager */
        $shippingManager = $this->app->make(ShippingManager::class);

        $shippingManager->extend('jnt', fn (Application $app): JntShippingDriver => $app->make(JntShippingDriver::class));
    }
}
