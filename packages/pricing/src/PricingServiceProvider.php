<?php

declare(strict_types=1);

namespace AIArmada\Pricing;

use AIArmada\Cart\Contracts\BuyablePriceResolver;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\CommerceSupport\Support\SettingsMigrationPath;
use AIArmada\Pricing\Contracts\CustomerPriceResolverInterface;
use AIArmada\Pricing\Contracts\PriceCalculatorInterface;
use AIArmada\Pricing\Contracts\SegmentPriceResolverInterface;
use AIArmada\Pricing\Contracts\TierResolverInterface;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Support\CustomerPriceResolver;
use AIArmada\Pricing\Support\SegmentPriceResolver;
use AIArmada\Pricing\Support\TierResolver;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class PricingServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('pricing')
            ->hasConfigFile()
            ->hasTranslations()
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(TierResolverInterface::class, TierResolver::class);
        $this->app->singleton(CustomerPriceResolverInterface::class, CustomerPriceResolver::class);
        $this->app->singleton(SegmentPriceResolverInterface::class, SegmentPriceResolver::class);
        $this->app->singleton(Services\PriceCalculator::class);
        $this->app->alias(Services\PriceCalculator::class, PriceCalculatorInterface::class);

        $this->registerCartPricingIntegration();

        $this->registerSettingsMigrationPath();
    }

    public function packageBooted(): void
    {
        if ($this->app->bound(PermissionCatalog::class)) {
            $this->app->make(PermissionCatalog::class)->registerModelActions(Price::class, ['updateAny', 'duplicate']);
        }
    }

    public function bootingPackage(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../database/settings' => database_path('settings'),
            ], 'pricing-settings');
        }
    }

    private function registerCartPricingIntegration(): void
    {
        if (! \interface_exists(BuyablePriceResolver::class)) {
            return;
        }

        $this->app->singleton(
            BuyablePriceResolver::class,
            Support\CartBuyablePriceResolver::class,
        );
    }

    private function registerSettingsMigrationPath(): void
    {
        SettingsMigrationPath::register($this->app, __DIR__ . '/../database/settings');
    }
}
