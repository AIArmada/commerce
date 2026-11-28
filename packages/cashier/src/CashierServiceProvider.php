<?php

declare(strict_types=1);

namespace AIArmada\Cashier;

use AIArmada\Cashier\Contracts\GatewayHealthProbe;
use AIArmada\Cashier\Drivers\ChipGateway;
use AIArmada\Cashier\Drivers\GatewayHealthDriver;
use AIArmada\Cashier\Drivers\StripeGateway;
use AIArmada\Cashier\EntryPoints\Console\WebhookReplayCommand;
use AIArmada\Cashier\Facades\Cashier as CashierFacade;
use AIArmada\Cashier\Queries\BillingAnalyticsQuery;
use AIArmada\Cashier\Support\BillingOwnerScope;
use AIArmada\Cashier\Support\CartIntegrationRegistrar;
use AIArmada\Cashier\Support\GatewayDetector;
use AIArmada\Cashier\Support\OwnerScopedQuery;
use AIArmada\CommerceSupport\Support\ConditionalMigrationLoader;
use Laravel\Octane\Events\RequestReceived;
use RuntimeException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/**
 * Service provider for the unified multi-gateway Cashier package.
 *
 * This package provides a unified interface for multiple payment gateways.
 * It does NOT create its own tables - subscriptions are stored in the
 * respective gateway package's tables (subscriptions for Stripe,
 * chip_subscriptions for CHIP).
 */
final class CashierServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('cashier')
            ->hasConfigFile()
            ->hasTranslations()
            ->hasCommands([
                WebhookReplayCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(GatewayManager::class, function ($app) {
            return new GatewayManager($app);
        });

        $this->app->alias(GatewayManager::class, 'cashier');
        $this->app->bind(GatewayHealthProbe::class, GatewayHealthDriver::class);

        $this->app->bind('cashier.gateway.stripe', static fn ($app): StripeGateway => new StripeGateway($app['config']->get('cashier.gateways.stripe', [])));
        $this->app->bind('cashier.gateway.chip', static fn ($app): ChipGateway => new ChipGateway($app['config']->get('cashier.gateways.chip', [])));

        // Register gateway detector and owner-scoped query
        $this->app->singleton(GatewayDetector::class);
        $this->app->singleton(OwnerScopedQuery::class);
        $this->app->scoped(BillingAnalyticsQuery::class);

        // Register cart integration
        $this->app->singleton(CartIntegrationRegistrar::class);
    }

    public function bootingPackage(): void
    {
        $this->registerPublishing();
        $this->loadStripeMigrationFallbacks();
        $this->registerOctaneListeners();

        $this->app->booted(static function (): void {
            $billableModel = BillingOwnerScope::billableModel();

            if ($billableModel === null) {
                if (BillingOwnerScope::ownerModeEnabled()) {
                    throw new RuntimeException('Cashier requires a configured billable Eloquent model when owner mode is enabled.');
                }

                Cashier::rememberOctaneDefaults();

                return;
            }

            Cashier::useCustomerModel($billableModel);
            Cashier::rememberOctaneDefaults();
        });

        // Register cart integration if cart package is installed
        $this->app->make(CartIntegrationRegistrar::class)->register();
    }

    /**
     * Get the services provided by the provider.
     *
     * @return array<string>
     */
    public function provides(): array
    {
        return [
            GatewayManager::class,
            CartIntegrationRegistrar::class,
            'cashier',
        ];
    }

    /**
     * Register the package's publishable resources.
     */
    protected function registerPublishing(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/cashier.php' => $this->app->configPath('cashier.php'),
            ], 'cashier-config');

            if (class_exists(\Laravel\Cashier\CashierServiceProvider::class)) {
                $migrationsPath = base_path('vendor/laravel/cashier/database/migrations');

                if (is_dir($migrationsPath)) {
                    $this->publishes([
                        $migrationsPath => $this->app->databasePath('migrations'),
                    ], 'cashier-stripe-migrations');
                }
            }
        }
    }

    protected function loadStripeMigrationFallbacks(): void
    {
        if (! class_exists(\Laravel\Cashier\CashierServiceProvider::class)) {
            return;
        }

        ConditionalMigrationLoader::loadDirectoryIfMissing(
            $this,
            base_path('vendor/laravel/cashier/database/migrations')
        );
    }

    private function registerOctaneListeners(): void
    {
        if (! class_exists(RequestReceived::class)) {
            return;
        }

        $this->app['events']->listen(RequestReceived::class, static function (): void {
            Cashier::restoreOctaneDefaults();
            app(GatewayManager::class)->forgetDrivers();
            CashierFacade::clearResolvedInstance(GatewayManager::class);
        });
    }
}
