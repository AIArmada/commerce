<?php

declare(strict_types=1);

namespace AIArmada\Cashier;

use AIArmada\Cashier\Authorization\CashierPermission;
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
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\CommerceSupport\Support\ConditionalMigrationLoader;
use Composer\InstalledVersions;
use Laravel\Octane\Events\RequestReceived;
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

        $this->app->singleton(GatewayDetector::class);
        $this->app->singleton(OwnerScopedQuery::class);
        $this->app->scoped(BillingAnalyticsQuery::class);

        $this->app->singleton(CartIntegrationRegistrar::class);
    }

    public function packageBooted(): void
    {
        if ($this->app->bound(PermissionCatalog::class)) {
            $this->app->make(PermissionCatalog::class)->registerEnum(CashierPermission::class, 'Cashier');
        }
    }

    public function bootingPackage(): void
    {
        $this->registerPublishing();
        $this->loadStripeMigrationFallbacks();
        $this->registerOctaneListeners();

        $this->app->booted(static function (): void {
            $billableModel = BillingOwnerScope::billableModel();

            if ($billableModel === null) {
                Cashier::rememberOctaneDefaults();

                return;
            }

            Cashier::useCustomerModel($billableModel);
            Cashier::rememberOctaneDefaults();
        });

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

            $migrationsPath = $this->stripeMigrationsPath();

            if ($migrationsPath !== null) {
                $this->publishes([
                    $migrationsPath => $this->app->databasePath('migrations'),
                ], 'cashier-stripe-migrations');
            }
        }
    }

    protected function loadStripeMigrationFallbacks(): void
    {
        $migrationsPath = $this->stripeMigrationsPath();

        if ($migrationsPath !== null) {
            ConditionalMigrationLoader::loadDirectoryIfMissing($this, $migrationsPath);
        }
    }

    private function stripeMigrationsPath(): ?string
    {
        if (! InstalledVersions::isInstalled('laravel/cashier')) {
            return null;
        }

        $installPath = InstalledVersions::getInstallPath('laravel/cashier');

        if ($installPath === null) {
            return null;
        }

        $path = realpath($installPath . '/database/migrations');

        return $path !== false && is_dir($path) ? $path : null;
    }

    private function registerOctaneListeners(): void
    {
        if (! class_exists(RequestReceived::class)) {
            return;
        }

        $this->app->make('events')->listen(RequestReceived::class, static function (): void {
            Cashier::restoreOctaneDefaults();
            app(GatewayManager::class)->forgetDrivers();
            CashierFacade::clearResolvedInstance(GatewayManager::class);
        });
    }
}
